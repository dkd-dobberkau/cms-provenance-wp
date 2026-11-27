/**
 * Record panel: fills the stamp, the record excerpt and the list of facts or
 * sources from the page's own JSON-LD provenance record, so the panel never
 * claims more than the record says. Same approach as the TYPO3 demo site.
 *
 * Everything is written with textContent; links from the record are used
 * only when they are http(s) URLs.
 */
(() => {
  const labels = Object.assign(
    {
      signedRecord: 'Signed record',
      unsignedRecord: 'Unsigned record',
      signed: 'Signed',
      recorded: 'Recorded',
      noKey: 'no key yet',
      pending: 'pending',
      level: 'Provenance record, level %1$s, %2$s',
      signedWith: 'signed with %s',
      notSigned: 'not signed',
      accessed: 'accessed %s',
      noListing: 'no listing',
      endpoint: '',
    },
    window.provenancePaperPanel || {},
  );

  const format = (template, ...values) =>
    values.reduce(
      (text, value, index) => text.replace(`%${index + 1}$s`, value).replace('%s', value),
      template,
    );

  const findRecord = () => {
    for (const script of document.querySelectorAll('script[type="application/ld+json"]')) {
      try {
        const data = JSON.parse(script.textContent);
        if (data && data.cpsConformance !== undefined) {
          return data;
        }
      } catch (error) {
        console.warn('[provenance-paper] Unreadable JSON-LD block', error);
      }
    }
    return null;
  };

  const element = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = String(text);
    return node;
  };

  const set = (selector, text) => {
    document.querySelectorAll(selector).forEach((node) => {
      node.textContent = text;
    });
  };

  const httpUrl = (value) => {
    try {
      const url = new URL(value, document.baseURI);
      return url.protocol === 'https:' || url.protocol === 'http:' ? url.href : null;
    } catch {
      return null;
    }
  };

  const formatDate = (value) => {
    const date = new Date(value);
    return Number.isNaN(date.getTime())
      ? value
      : date.toLocaleDateString(document.documentElement.lang || 'en', {
          day: 'numeric',
          month: 'short',
          year: 'numeric',
        });
  };

  const shorten = (value, length = 22) =>
    typeof value === 'string' && value.length > length ? `${value.slice(0, length)}…` : value;

  const renderFragment = (target, entries) => {
    if (!target) return;
    target.textContent = '';
    target.append(element('span', 'pp-punct', '{'), '\n');
    entries.forEach(([key, value], index) => {
      const pending = value === undefined || value === null;
      target.append(
        '  ',
        element('span', 'pp-key', `"${key}"`),
        element('span', 'pp-punct', ': '),
        element('span', pending ? 'pp-pending' : 'pp-val', `"${pending ? labels.pending : value}"`),
        element('span', 'pp-punct', index < entries.length - 1 ? ',' : ''),
        '\n',
      );
    });
    target.append(element('span', 'pp-punct', '}'));
  };

  const renderList = (section, items, renderItem) => {
    if (!section || items.length === 0) return;
    const list = section.querySelector('ol');
    items.forEach((item) => list.append(renderItem(item)));
    section.hidden = false;
  };

  const asList = (value) => (Array.isArray(value) ? value : value ? [value] : []);

  // The hero pattern's site stamp: the level the audit endpoint claims for the
  // whole site. Independent of the page's own record, so it runs on every page.
  const renderSiteStamp = async () => {
    const stamp = document.querySelector('.pp-site-stamp');
    const endpoint = httpUrl(labels.endpoint || '');
    if (!stamp || !endpoint) return;
    const put = (className, text) => {
      const node = stamp.querySelector(className);
      if (node) node.textContent = text;
    };
    try {
      const response = await fetch(endpoint, { headers: { Accept: 'application/json' } });
      const listing = response.ok ? await response.json() : null;
      if (!listing || listing.cpsConformance === undefined) throw new Error(`HTTP ${response.status}`);
      put('.pp-stamp-level', `L${listing.cpsConformance}`);
    } catch (error) {
      put('.pp-stamp-level', 'L–');
      put('.pp-stamp-note', labels.noListing);
      console.warn('[provenance-paper] Audit endpoint not readable', error);
    }
  };

  renderSiteStamp();

  const record = findRecord();
  if (!record) return;

  const signature = record.signature || {};
  const signed = Boolean(signature.signatureValue);
  const level = `L${record.cpsConformance}`;
  document.body.classList.toggle('pp-is-signed', signed);

  set('[data-cps-status]', signed ? labels.signedRecord : labels.unsignedRecord);
  set('[data-cps-stamp-top]', signed ? labels.signed : labels.recorded);
  set('[data-cps-stamp-level]', level);
  set('[data-cps-stamp-bottom]', signed ? signature.algorithm : labels.noKey);
  set(
    '[data-cps-stamp-text]',
    format(labels.level, level, signed ? format(labels.signedWith, signature.algorithm) : labels.notSigned),
  );

  renderFragment(document.querySelector('[data-cps-fragment]'), [
    ['@type', record['@type']],
    ['headline', record.headline],
    ['datePublished', record.datePublished],
    ['lastSubstantiveRevision', record.lastSubstantiveRevision],
    ['contentHash', shorten(record.contentHash)],
    ['keyId', signed ? signature.keyId : null],
    ['signature', signed ? shorten(signature.signatureValue, 16) : null],
  ]);

  renderList(document.querySelector('[data-cps-facts]'), asList(record.claim), (claim) => {
    const item = element('li');
    const link = element('a', '', claim.text || claim.object || claim['@id']);
    const anchor = String(claim['@id'] || '').split('#')[1];
    if (anchor) link.href = `#${encodeURIComponent(anchor)}`;
    item.append(link, element('span', 'pp-panel-meta', claim.confidence || ''));
    return item;
  });

  renderList(document.querySelector('[data-cps-sources]'), asList(record.citation), (source) => {
    const item = element('li');
    const url = httpUrl(source.url);
    const name = source.name || source.url;
    if (url) {
      const link = element('a', '', name);
      link.href = url;
      link.rel = 'noopener';
      item.append(link);
    } else {
      item.append(element('span', '', name));
    }
    if (source.accessDate) {
      item.append(element('span', 'pp-panel-meta', format(labels.accessed, formatDate(source.accessDate))));
    }
    return item;
  });

  document.querySelectorAll('[data-cps-panel]').forEach((panel) => {
    panel.hidden = false;
  });
})();
