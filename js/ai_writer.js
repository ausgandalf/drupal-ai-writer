/**
 * @file
 * AI Writer — sends the prompt to the backend and drops the result into the
 * body CKEditor 5 editor (falling back to the raw textarea).
 */
((Drupal, drupalSettings, once) => {
  'use strict';

  /**
   * Fetch a fresh CSRF session token for the AJAX request.
   */
  const getCsrfToken = (tokenUrl) =>
    fetch(tokenUrl, { credentials: 'same-origin' }).then((r) => r.text());

  /**
   * Find the target editor textarea on the form.
   *
   * Prefers a field named like "body", otherwise the first CKEditor-enabled
   * textarea on the page.
   */
  const findTargetTextarea = (form) => {
    const textareas = Array.from(form.querySelectorAll('textarea'));
    const byBody = textareas.find((el) =>
      /(^|\[)body(\]|$)/.test(el.getAttribute('name') || ''),
    );
    if (byBody) {
      return byBody;
    }
    return (
      textareas.find((el) => el.hasAttribute('data-ckeditor5-id')) ||
      textareas[0] ||
      null
    );
  };

  /**
   * Insert generated HTML into the given textarea / its CKEditor 5 instance.
   */
  const insertContent = (textarea, html) => {
    if (!textarea) {
      return false;
    }

    const editorId = textarea.getAttribute('data-ckeditor5-id');
    if (
      editorId &&
      Drupal.CKEditor5Instances &&
      Drupal.CKEditor5Instances.has(editorId)
    ) {
      const editor = Drupal.CKEditor5Instances.get(editorId);
      const existing = editor.getData();
      editor.setData(existing ? `${existing}\n${html}` : html);
      return true;
    }

    // Plain textarea fallback (no WYSIWYG, or editor not yet attached).
    textarea.value = textarea.value ? `${textarea.value}\n${html}` : html;
    textarea.dispatchEvent(new Event('change', { bubbles: true }));
    return true;
  };

  const setStatus = (statusEl, message, type) => {
    if (!statusEl) {
      return;
    }
    statusEl.textContent = message || '';
    statusEl.className = `ai-writer__status${type ? ` ai-writer__status--${type}` : ''}`;
  };

  Drupal.behaviors.aiWriter = {
    attach(context) {
      const settings = drupalSettings.aiWriter || {};

      once('ai-writer', '.ai-writer__generate', context).forEach((button) => {
        const wrapper = button.closest('.ai-writer') || context;
        const form = button.closest('form');
        const promptEl = wrapper.querySelector('.ai-writer__prompt');
        const statusEl = wrapper.querySelector('.ai-writer__status');

        button.addEventListener('click', (event) => {
          // This is not a form submit button — never let it submit the node.
          event.preventDefault();

          const prompt = (promptEl && promptEl.value ? promptEl.value : '').trim();
          if (!prompt) {
            setStatus(statusEl, Drupal.t('Please enter an instruction first.'), 'error');
            if (promptEl) {
              promptEl.focus();
            }
            return;
          }

          button.disabled = true;
          setStatus(statusEl, Drupal.t('Generating draft…'), 'loading');

          getCsrfToken(settings.tokenUrl)
            .then((token) =>
              fetch(settings.generateUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                  'Content-Type': 'application/json',
                  'X-CSRF-Token': token,
                },
                body: JSON.stringify({ prompt }),
              }),
            )
            .then(async (response) => {
              const data = await response.json().catch(() => ({}));
              if (!response.ok) {
                throw new Error(
                  data.error || Drupal.t('The request failed. Please try again.'),
                );
              }
              return data;
            })
            .then((data) => {
              const textarea = findTargetTextarea(form);
              const inserted = insertContent(textarea, data.html || '');
              if (inserted) {
                setStatus(
                  statusEl,
                  Drupal.t('Draft added to the content below. Review and edit as needed.'),
                  'success',
                );
              } else {
                setStatus(
                  statusEl,
                  Drupal.t('Could not find a content field to insert into.'),
                  'error',
                );
              }
            })
            .catch((error) => {
              setStatus(statusEl, error.message, 'error');
            })
            .finally(() => {
              button.disabled = false;
            });
        });
      });
    },
  };
})(Drupal, drupalSettings, once);
