/**
 * Addi control panel behaviour.
 *
 * Secondary actions (delete) post with Craft.sendActionRequest from buttons carrying
 * `data-addi-action` — never a nested form, which would corrupt the page's own form.
 */
(function () {
  'use strict';

  document.addEventListener('click', function (event) {
    var button = event.target.closest('[data-addi-action]');

    if (!button) {
      return;
    }

    event.preventDefault();

    var message = button.getAttribute('data-addi-confirm');

    if (message && !window.confirm(message)) {
      return;
    }

    var data = {};

    try {
      data = JSON.parse(button.getAttribute('data-addi-params') || '{}');
    } catch (e) {
      data = {};
    }

    Craft.sendActionRequest('POST', button.getAttribute('data-addi-action'), { data: data })
      .then(function (response) {
        var redirect = button.getAttribute('data-addi-redirect');

        if (response.data && response.data.message) {
          Craft.cp.displayNotice(response.data.message);
        }

        if (response.data && response.data.reportUrl) {
          var target = document.querySelector('[data-addi-report-url]');

          if (target) {
            target.value = response.data.reportUrl;
          }
        }

        if (redirect) {
          window.location.href = redirect;
        } else if (button.hasAttribute('data-addi-reload')) {
          window.location.reload();
        }
      })
      .catch(function (error) {
        var message = error && error.response && error.response.data && error.response.data.message;
        Craft.cp.displayError(message || Craft.t('addi', 'Something went wrong.'));
      });
  });
})();
