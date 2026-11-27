/**
 * Block editor: reset the provenance meta box after each save.
 *
 * The block editor posts the meta box form after the post itself but never
 * reloads the box. "This save is a substantive revision" and "Confirm the
 * content as still accurate" are one-shot actions; left ticked, the next save
 * (a typo fix) would count as substantive again. After a successful save this
 * clears both and shows the dates the server now holds, and reports facts
 * that were not saved.
 */
(() => {
  const { select, subscribe } = window.wp.data;
  const field = (window.cmsProvenanceEditor || {}).field || 'cps_provenance';
  let wasSavingMetaBoxes = false;

  const render = (status) => {
    const none = document.querySelector('[data-cps-none]');
    const dates = document.querySelector('[data-cps-dates]');
    if (!none || !dates) return;
    none.hidden = Boolean(status);
    dates.hidden = !status;
    document.querySelectorAll('[data-cps-field]').forEach((node) => {
      const value = status ? status[node.dataset.cpsField] : null;
      node.textContent = value || '–';
    });
  };

  // Facts that were not saved: in the box, and as one editor notice.
  const renderProblems = (problems) => {
    const box = document.querySelector('[data-cps-fact-problems]');
    if (box) {
      const list = box.querySelector('ul');
      list.textContent = '';
      problems.forEach((problem) => list.append(Object.assign(document.createElement('li'), { textContent: problem })));
      box.hidden = problems.length === 0;
    }
    const notices = window.wp.data.dispatch('core/notices');
    notices.removeNotice('cms-provenance-facts');
    if (problems.length > 0) {
      notices.createWarningNotice(`Provenance: ${problems.length} fact(s) not saved. ${problems.join(' ')}`, {
        id: 'cms-provenance-facts',
      });
    }
  };

  const refresh = async () => {
    document
      .querySelectorAll('input[name="cps_substantive"], input[name="cps_maintained"]')
      .forEach((checkbox) => {
        checkbox.checked = false;
      });

    const editor = select('core/editor');
    const id = editor.getCurrentPostId();
    const type = select('core').getPostType(editor.getCurrentPostType());
    if (!id || !type || !type.rest_base) return;

    try {
      const post = await window.wp.apiFetch({
        path: `/${type.rest_namespace || 'wp/v2'}/${type.rest_base}/${id}?context=edit&_fields=${field}`,
      });
      const value = post[field] || {};
      render(value.record || null);
      renderProblems(value.factProblems || []);
    } catch (error) {
      console.warn('[cms-provenance] Could not refresh the provenance box', error);
    }
  };

  subscribe(() => {
    const editPost = select('core/edit-post');
    const saving = Boolean(editPost && editPost.isSavingMetaBoxes && editPost.isSavingMetaBoxes());
    if (wasSavingMetaBoxes && !saving && select('core/editor').didPostSaveRequestSucceed()) {
      refresh();
    }
    wasSavingMetaBoxes = saving;
  });
})();
