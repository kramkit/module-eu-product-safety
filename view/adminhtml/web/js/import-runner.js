define(['mage/translate'], function ($t) {
    'use strict';

    return function (config, form) {
        var run = form.querySelector('[data-import-run]'),
            stop = form.querySelector('[data-import-stop]'),
            progress = form.querySelector('[data-import-progress]'),
            paused = false,
            active = false;

        function pause() {
            paused = true;
            stop.disabled = true;
        }

        function resumeAfterError(message) {
            progress.textContent = message;
            active = false;
            stop.hidden = true;
            run.disabled = false;
        }

        function step(payload) {
            var next = payload.get('phase') === 'preview' ? ['preview'] : ['verifying', 'staging'];

            window.fetch(form.action, {
                method: 'POST',
                credentials: 'same-origin',
                body: payload
            }).then(function (response) {
                if (!response.ok || response.redirected) {
                    throw new Error('Request unavailable');
                }
                return response.json();
            }).then(function (data) {
                if (data.error) {
                    resumeAfterError(data.error);
                } else if (paused || next.indexOf(data.status) < 0) {
                    window.location.reload();
                } else {
                    if (data.status === 'preview') {
                        progress.textContent = $t('Previewed %1 of %2 rows').replace('%1', data.previewed).replace('%2', data.total);
                    } else if (data.status === 'verifying') {
                        progress.textContent = $t('Rechecked %1 of %2 rows').replace('%1', data.verified).replace('%2', data.total);
                    } else {
                        progress.textContent = $t('Staged %1 of %2 rows').replace('%1', data.staged).replace('%2', data.total);
                    }
                    step(payload);
                }
            }).catch(function () {
                resumeAfterError($t('This step could not finish. Reload the job and resume from its saved progress.'));
            });
        }

        stop.addEventListener('click', pause);
        form.addEventListener('submit', function (event) {
            var payload;

            event.preventDefault();
            if (active) {
                return;
            }
            active = true;
            paused = false;
            run.disabled = true;
            stop.hidden = false;
            stop.disabled = false;
            payload = new window.FormData(form);
            payload.set('response', 'json');
            progress.textContent = $t('Processing the next batch…');
            step(payload);
        });
    };
});
