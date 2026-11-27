/**
 * Block editor: "Provenance" panel in the document sidebar and "Fact" button
 * in the rich text toolbar. Plain JavaScript with wp.element.createElement, so
 * the plugin needs no build step.
 *
 * - Record dates, from the `cps_provenance` REST field of the post.
 * - "Substantive revision" and "confirm as accurate": one-shot actions, sent
 *   to the revision route after a successful save, then cleared.
 * - Sources and facts: post meta, saved with the post. The server checks
 *   them after each save and reports problems in `cps_provenance`.
 * - "Fact" button: select words, press it, and a new fact quoting them opens
 *   in the panel. The text itself is not changed; the page wraps the words in
 *   span#fact-{id} when it is served.
 */
(() => {
  const { createElement: el, Fragment, useState, useEffect, useRef } = wp.element;
  const { __, sprintf } = wp.i18n;
  const { useSelect, useDispatch, select, dispatch } = wp.data;
  const { registerPlugin } = wp.plugins;
  const { PluginDocumentSettingPanel } = wp.editor;
  const { registerFormatType } = wp.richText;
  const { RichTextToolbarButton } = wp.blockEditor;
  const {
    Button, CheckboxControl, Notice, SelectControl, TextControl, TextareaControl, ToggleControl,
  } = wp.components;

  const config = window.cmsProvenanceSidebar || {};
  const FACTS = config.factsMeta || '_cps_facts';
  const SOURCES = config.sourcesMeta || '_cps_sources';
  const FIELD = config.restField || 'cps_provenance';
  const PANEL = 'provenance';
  const PANEL_ID = `cms-provenance/${PANEL}`;

  // The toolbar button asks the panel to open a fact; the panel listens.
  const openListeners = new Set();
  const requestOpen = (index) => openListeners.forEach((listener) => listener(index));

  const editedMeta = () => select('core/editor').getEditedPostAttribute('meta') || {};
  const listOf = (value) => (Array.isArray(value) ? value : []);

  const slug = (text) => text
    .normalize('NFKD')
    .replace(/[̀-ͯ]/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 40)
    .replace(/-+$/g, '') || 'fact';

  const uniqueId = (base, facts) => {
    const taken = new Set(facts.map((fact) => fact.id));
    let id = base;
    for (let n = 2; taken.has(id); n += 1) id = `${base}-${n}`;
    return id;
  };

  const openPanel = () => {
    const editPost = dispatch('core/edit-post');
    if (editPost && editPost.openGeneralSidebar) editPost.openGeneralSidebar('edit-post/document');
    const editor = select('core/editor');
    const opened = editor.isEditorPanelOpened ? editor.isEditorPanelOpened(PANEL_ID) : true;
    if (!opened && dispatch('core/editor').toggleEditorPanelOpened) {
      dispatch('core/editor').toggleEditorPanelOpened(PANEL_ID);
    }
  };

  // ---------------------------------------------------------------- toolbar

  registerFormatType('cms-provenance/fact', {
    title: __('Fact', 'cms-provenance'),
    tagName: 'span',
    className: 'cps-fact-marker', // never applied: the button only reads the selection
    edit: ({ value }) => el(RichTextToolbarButton, {
      icon: 'tag',
      title: __('Fact', 'cms-provenance'),
      onClick: () => {
        const quote = value.text.slice(value.start, value.end).replace(/\s+/g, ' ').trim();
        if (!quote) {
          dispatch('core/notices').createWarningNotice(__('Select the words the fact quotes, then press "Fact".', 'cms-provenance'), { type: 'snackbar' });
          return;
        }
        const facts = listOf(editedMeta()[FACTS]);
        const fact = { id: uniqueId(slug(quote), facts), text: quote, subject: '', predicate: '', object: '' };
        dispatch('core/editor').editPost({ meta: { [FACTS]: [...facts, fact] } });
        openPanel();
        requestOpen(facts.length);
        dispatch('core/notices').createInfoNotice(
          sprintf(__('Fact "%s" added. Describe it in the Provenance panel.', 'cms-provenance'), quote),
          { type: 'snackbar' },
        );
      },
    }),
  });

  // ------------------------------------------------------------------ panel

  const Dates = ({ record }) => {
    if (!record) {
      return el('p', { className: 'cps-muted' }, __('The record is created when the post is first published.', 'cms-provenance'));
    }
    const row = (label, value) => el(Fragment, null, el('dt', null, label), el('dd', null, value || '–'));
    return el('dl', { className: 'cps-dates' },
      row(__('First published', 'cms-provenance'), record.firstPublished),
      row(__('Last substantive revision', 'cms-provenance'), record.lastSubstantiveRevision),
      row(__('Confirmed as accurate', 'cms-provenance'), record.maintainedDate));
  };

  const FactEditor = ({ fact, index, open, onToggle, onChange, onRemove }) => {
    const set = (key) => (value) => onChange({ ...fact, [key]: value });
    const isUri = fact.object !== null && typeof fact.object === 'object';
    const objectValue = isUri ? fact.object['@id'] || '' : fact.object || '';
    const title = fact.text ? `“${fact.text}”` : sprintf(__('Fact %d', 'cms-provenance'), index + 1);

    return el('div', { className: 'cps-fact-card' },
      el(Button, {
        className: 'cps-fact-toggle', variant: 'link', 'aria-expanded': open, onClick: onToggle,
      }, title),
      fact.id ? el('code', { className: 'cps-fact-id' }, `#fact-${fact.id}`) : null,
      open && el('div', { className: 'cps-fact-fields' },
        el(TextareaControl, { label: __('Quoted words', 'cms-provenance'), help: __('Exactly as in the text, within one paragraph.', 'cms-provenance'), value: fact.text || '', onChange: set('text'), rows: 2 }),
        el(TextControl, { label: __('Id', 'cms-provenance'), help: __('Letters, digits, "-" and "_"; unique across the site.', 'cms-provenance'), value: fact.id || '', onChange: set('id') }),
        el(TextControl, { label: __('Subject (URI)', 'cms-provenance'), type: 'url', value: fact.subject || '', onChange: set('subject'), placeholder: 'https://www.wikidata.org/entity/…' }),
        el(TextControl, { label: __('Predicate', 'cms-provenance'), help: __('A URI, or a schema.org term such as foundingDate.', 'cms-provenance'), value: fact.predicate || '', onChange: set('predicate') }),
        el(TextControl, {
          label: __('Object', 'cms-provenance'),
          type: isUri ? 'url' : 'text',
          value: objectValue,
          onChange: (value) => onChange({ ...fact, object: isUri ? { '@id': value } : value }),
        }),
        el(ToggleControl, {
          label: __('The object is a URI', 'cms-provenance'),
          checked: isUri,
          onChange: (checked) => onChange({ ...fact, object: checked ? { '@id': objectValue } : objectValue }),
        }),
        el(TextControl, { label: __('Evidence (URI)', 'cms-provenance'), type: 'url', value: fact.evidence || '', onChange: set('evidence') }),
        el(SelectControl, {
          label: __('Confidence', 'cms-provenance'),
          value: fact.confidence || '',
          options: [
            { label: '–', value: '' },
            { label: __('measured', 'cms-provenance'), value: 'measured' },
            { label: __('estimated', 'cms-provenance'), value: 'estimated' },
            { label: __('asserted', 'cms-provenance'), value: 'asserted' },
          ],
          onChange: set('confidence'),
        }),
        el(TextControl, { label: __('Valid from', 'cms-provenance'), type: 'date', value: fact.validFrom || '', onChange: set('validFrom') }),
        el(TextControl, { label: __('Valid until', 'cms-provenance'), type: 'date', value: fact.validUntil || '', onChange: set('validUntil') }),
        el(Button, { variant: 'secondary', isDestructive: true, onClick: onRemove }, __('Remove fact', 'cms-provenance'))));
  };

  const SourceEditor = ({ source, onChange, onRemove }) => {
    const set = (key) => (value) => onChange({ ...source, [key]: value });
    return el('div', { className: 'cps-source-card' },
      el(TextControl, { label: __('URL', 'cms-provenance'), type: 'url', value: source.url || '', onChange: set('url') }),
      el(TextControl, { label: __('What it supports', 'cms-provenance'), value: source.name || '', onChange: set('name') }),
      el(TextControl, { label: __('Accessed', 'cms-provenance'), type: 'date', value: source.accessDate || '', onChange: set('accessDate') }),
      el(Button, { variant: 'link', isDestructive: true, onClick: onRemove }, __('Remove source', 'cms-provenance')));
  };

  const ProvenancePanel = () => {
    const { meta, post, isSaving, isAutosaving, saved } = useSelect((s) => {
      const editor = s('core/editor');
      return {
        meta: editor.getEditedPostAttribute('meta') || {},
        post: editor.getCurrentPost(),
        isSaving: editor.isSavingPost(),
        isAutosaving: editor.isAutosavingPost(),
        saved: editor.didPostSaveRequestSucceed(),
      };
    }, []);
    const { editPost } = useDispatch('core/editor');
    const { createErrorNotice } = useDispatch('core/notices');

    const [substantive, setSubstantive] = useState(false);
    const [maintained, setMaintained] = useState(false);
    const [recordOverride, setRecordOverride] = useState(null);
    const [openFact, setOpenFact] = useState(null);
    const wasSaving = useRef(false);

    useEffect(() => {
      openListeners.add(setOpenFact);
      return () => openListeners.delete(setOpenFact);
    }, []);

    // After a successful (non-auto) save: run the one-shot actions, then clear them.
    useEffect(() => {
      const finished = wasSaving.current && !isSaving;
      wasSaving.current = isSaving && !isAutosaving;
      if (!finished || !saved) return;
      setRecordOverride(null);
      if (!substantive && !maintained) return;
      wp.apiFetch({
        path: sprintf(config.revisionPath || '/cms-provenance/v1/posts/%d/revision', post.id),
        method: 'POST',
        data: { substantive, maintained },
      }).then((response) => {
        setRecordOverride(response.record || null);
      }).catch((error) => {
        createErrorNotice(sprintf(__('Provenance: %s', 'cms-provenance'), error.message || __('the revision could not be recorded.', 'cms-provenance')), { type: 'snackbar' });
      }).finally(() => {
        setSubstantive(false);
        setMaintained(false);
      });
    }, [isSaving, isAutosaving, saved]);

    const status = (post && post[FIELD]) || {};
    const record = recordOverride || status.record || null;
    const problems = listOf(status.factProblems);
    const facts = listOf(meta[FACTS]);
    const sources = listOf(meta[SOURCES]);

    const setFacts = (next) => editPost({ meta: { [FACTS]: next } });
    const setSources = (next) => editPost({ meta: { [SOURCES]: next } });

    return el(PluginDocumentSettingPanel, { name: PANEL, title: __('Provenance', 'cms-provenance'), className: 'cps-panel' },
      el(Dates, { record }),
      record && el(CheckboxControl, {
        label: __('This save is a substantive revision', 'cms-provenance'),
        help: __('Leave unchecked for typo fixes and technical saves. Applies to the next save only.', 'cms-provenance'),
        checked: substantive,
        onChange: setSubstantive,
      }),
      record && el(CheckboxControl, {
        label: __('Confirm the content as still accurate', 'cms-provenance'),
        help: __('Applies to the next save only.', 'cms-provenance'),
        checked: maintained,
        onChange: setMaintained,
      }),

      el('h3', { className: 'cps-heading' }, __('Facts', 'cms-provenance')),
      problems.length > 0 && el(Notice, { status: 'warning', isDismissible: false },
        el('p', null, __('Not published until fixed:', 'cms-provenance')),
        el('ul', null, problems.map((problem) => el('li', { key: problem }, problem)))),
      facts.length === 0 && el('p', { className: 'cps-muted' }, __('Select words in the text and press "Fact" in the toolbar, or add one here.', 'cms-provenance')),
      facts.map((fact, index) => el(FactEditor, {
        key: index,
        fact,
        index,
        open: openFact === index,
        onToggle: () => setOpenFact(openFact === index ? null : index),
        onChange: (changed) => setFacts(facts.map((item, i) => (i === index ? changed : item))),
        onRemove: () => {
          setFacts(facts.filter((_, i) => i !== index));
          setOpenFact(null);
        },
      })),
      el(Button, {
        variant: 'secondary',
        onClick: () => {
          setFacts([...facts, { id: '', text: '', subject: '', predicate: '', object: '' }]);
          setOpenFact(facts.length);
        },
      }, __('Add fact', 'cms-provenance')),

      el('h3', { className: 'cps-heading' }, __('Sources', 'cms-provenance')),
      sources.map((source, index) => el(SourceEditor, {
        key: index,
        source,
        onChange: (changed) => setSources(sources.map((item, i) => (i === index ? changed : item))),
        onRemove: () => setSources(sources.filter((_, i) => i !== index)),
      })),
      el(Button, {
        variant: 'secondary',
        onClick: () => setSources([...sources, { url: '', name: '', accessDate: new Date().toISOString().slice(0, 10) }]),
      }, __('Add source', 'cms-provenance')));
  };

  registerPlugin('cms-provenance', { render: ProvenancePanel, icon: 'shield' });
})();
