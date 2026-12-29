/* global dtSignalBot */
/**
 * Adds the Signal panel to the user details modal in User Management. The theme has no hook for
 * that modal, so this wraps window.open_user_modal and appends a section to the General tab.
 */
jQuery(function () {
  'use strict';

  const original = window.open_user_modal;
  if (typeof original !== 'function' || !window.dtSignalBotPanel) {
    return;
  }

  function section() {
    let node = document.getElementById('dt-signal-bot-user-section');
    if (!node) {
      const host =
        document.getElementById('general') ||
        document.getElementById('user_modal_content');
      if (!host) {
        return null;
      }
      node = document.createElement('div');
      node.id = 'dt-signal-bot-user-section';
      node.className = 'bordered-box';
      node.style.marginTop = '1rem';
      const heading = document.createElement('h4');
      heading.textContent = dtSignalBot.translations.title;
      const body = document.createElement('div');
      body.className = 'dt-signal-bot-user-panel';
      node.appendChild(heading);
      node.appendChild(body);
      host.insertBefore(node, host.firstChild);
    }
    return node.querySelector('.dt-signal-bot-user-panel');
  }

  window.open_user_modal = function (userId, ...rest) {
    const result = original.call(this, userId, ...rest);
    const body = section();
    if (body && userId) {
      window.dtSignalBotPanel.render(body, userId);
    }
    return result;
  };

  // The theme opens the modal on load for /user-management/user/<id>, before this script ran.
  if (window.current_user_lookup) {
    const body = section();
    if (body) {
      window.dtSignalBotPanel.render(body, window.current_user_lookup);
    }
  }
});
