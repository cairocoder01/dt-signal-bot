/* global dtSignalBot */
/**
 * Renders the Link Signal panel into any element with class `dt-signal-bot-panel` and a
 * `data-user-id`, and exposes window.dtSignalBotPanel.render(element, userId) for pages that
 * build the element themselves (User Management).
 */
(function () {
  'use strict';

  const t = dtSignalBot.translations;

  // The latest render of each container. User Management reuses one container for every user, so a
  // slow response for the previous user must not replace the panel of the one shown now.
  const latestRender = new WeakMap();

  function api(method, path) {
    return fetch(dtSignalBot.root + path, {
      method,
      credentials: 'same-origin',
      headers: { 'X-WP-Nonce': dtSignalBot.nonce },
    }).then((response) =>
      response.json().then((body) => {
        if (!response.ok) {
          const error = new Error(
            body && body.message ? body.message : t.error,
          );
          error.code = body && body.code;
          throw error;
        }
        return body;
      }),
    );
  }

  function formatDate(unix) {
    return new Date(unix * 1000).toLocaleString();
  }

  function sprintf(template, ...values) {
    let i = 0;
    // One pass, so a "%s" inside a value (such as the site name) is left alone.
    return template.replace(/%(?:(\d+)\$)?s/g, (m, n) =>
      n ? values[Number(n) - 1] : values[i++],
    );
  }

  function el(tag, attrs, children) {
    const node = document.createElement(tag);
    Object.entries(attrs || {}).forEach(([key, value]) => {
      if (key === 'text') {
        node.textContent = value;
      } else if (key === 'onClick') {
        node.addEventListener('click', value);
      } else {
        node.setAttribute(key, value);
      }
    });
    (children || []).forEach((child) => child && node.appendChild(child));
    return node;
  }

  function who(ref) {
    return ref && ref.name ? ref.name : t.system;
  }

  function statusText(status) {
    switch (status.status) {
      case 'active':
        return sprintf(
          t.status_active,
          formatDate(status.linked_at),
          who(status.linked_by),
        );
      case 'pending':
        return sprintf(
          t.status_pending,
          who(status.pending_code.created_by),
          formatDate(status.pending_code.expires_at),
        );
      case 'revoked':
        return sprintf(
          t.status_revoked,
          formatDate(status.revoked_at),
          who(status.revoked_by),
        );
      default:
        return t.status_none;
    }
  }

  // navigator.clipboard only exists on HTTPS pages, so fall back to copying the selection.
  function copyFrom(textarea) {
    const copySelection = () => {
      textarea.focus();
      textarea.select();
      return document.execCommand('copy');
    };
    if (!navigator.clipboard) {
      return Promise.resolve(copySelection());
    }
    return navigator.clipboard
      .writeText(textarea.value)
      .then(() => true, copySelection);
  }

  /** The message an admin can send to the person, with the bot's link and the code. */
  function messageToSend(newCode) {
    const textarea = el('textarea', {
      class: 'dt-signal-bot-message',
      readonly: 'readonly',
      rows: '8',
    });
    textarea.value = sprintf(
      t.message,
      dtSignalBot.site_name,
      dtSignalBot.bot_link,
      newCode.code,
      formatDate(newCode.expires_at),
    );
    const result = el('span', { role: 'status' });
    const copy = el('button', {
      type: 'button',
      class: 'button dt-signal-bot-copy',
      style: 'margin: 0 0.5rem 0 0',
      text: t.copy_message,
      onClick: () =>
        copyFrom(textarea).then((copied) => {
          result.textContent = copied ? t.copied : t.copy_failed;
        }),
    });
    return el('div', {}, [
      el('label', {}, [el('span', { text: t.message_label }), textarea]),
      copy,
      result,
    ]);
  }

  function openSignalLink() {
    return el('a', {
      class: 'button dt-signal-bot-open',
      style: 'margin-bottom: 0',
      href: dtSignalBot.bot_link,
      target: '_blank',
      rel: 'noopener noreferrer',
      text: t.open_signal,
    });
  }

  function render(container, userId) {
    const isSelf = Number(userId) === Number(dtSignalBot.current_user_id);
    const thisRender = {};
    latestRender.set(container, thisRender);
    const isStale = () => latestRender.get(container) !== thisRender;
    container.textContent = t.loading;

    function show(status, newCode) {
      if (isStale()) {
        return;
      }
      container.textContent = '';
      container.appendChild(
        el('p', { class: 'dt-signal-bot-status', text: statusText(status) }),
      );

      if (status.status === 'active' && status.pending_code) {
        container.appendChild(
          el('p', {
            text: sprintf(
              t.status_new_code_pending,
              formatDate(status.pending_code.expires_at),
            ),
          }),
        );
      }
      if (!status.feature_enabled) {
        container.appendChild(
          el('p', { class: 'dt-signal-bot-warning', text: t.feature_disabled }),
        );
      } else if (!status.enabled) {
        container.appendChild(
          el('p', { class: 'dt-signal-bot-warning', text: t.user_not_enabled }),
        );
      }

      if (newCode) {
        container.appendChild(
          el('div', { class: 'callout warning dt-signal-bot-code' }, [
            el('strong', { text: t.code_heading }),
            el('p', {
              class: 'dt-signal-bot-code-value',
              style:
                'font-family: monospace; font-size: 1.8rem; letter-spacing: 0.15em; margin: 0.25rem 0;',
              text: newCode.code,
            }),
            el('p', {
              text: sprintf(t.code_expires, formatDate(newCode.expires_at)),
            }),
            el('p', { text: isSelf ? t.code_warning_self : t.code_warning }),
            dtSignalBot.bot_link &&
              (isSelf ? openSignalLink() : messageToSend(newCode)),
          ]),
        );
      }

      const buttons = el('div', { class: 'dt-signal-bot-actions' });
      const button = (label, cls, onClick) =>
        el('button', {
          type: 'button',
          class: 'button ' + cls,
          style: 'margin-right: 0.5rem',
          text: label,
          onClick,
        });

      if (status.feature_enabled && status.enabled) {
        const hasPending = !!status.pending_code;
        const label =
          status.status === 'none' || status.status === 'revoked'
            ? t.create_code
            : t.create_new_code;
        buttons.appendChild(
          button(label, '', () => {
            if (hasPending && !window.confirm(t.confirm_replace_code)) {
              return;
            }
            run(
              api('POST', 'users/' + userId + '/code').then((body) =>
                show(body.status, body),
              ),
            );
          }),
        );
      }
      if (status.pending_code) {
        buttons.appendChild(
          button(t.cancel_code, 'hollow', () => {
            run(
              api('DELETE', 'users/' + userId + '/code').then((body) =>
                show(body.status),
              ),
            );
          }),
        );
      }
      if (status.status === 'active') {
        buttons.appendChild(
          button(t.unlink, 'alert hollow', () => {
            if (!window.confirm(t.confirm_unlink)) {
              return;
            }
            run(
              api('DELETE', 'users/' + userId + '/link').then((body) =>
                show(body.status),
              ),
            );
          }),
        );
      }
      container.appendChild(buttons);
    }

    function run(promise) {
      container.querySelectorAll('button').forEach((b) => (b.disabled = true));
      return promise.catch((error) => {
        if (isStale()) {
          return;
        }
        container.appendChild(
          el('p', {
            class: 'dt-signal-bot-error',
            text: error.message || t.error,
          }),
        );
        container
          .querySelectorAll('button')
          .forEach((b) => (b.disabled = false));
      });
    }

    run(api('GET', 'users/' + userId).then((status) => show(status)));
  }

  window.dtSignalBotPanel = { render };

  document
    .querySelectorAll('.dt-signal-bot-panel[data-user-id]')
    .forEach((node) => {
      render(node, node.getAttribute('data-user-id'));
    });
})();
