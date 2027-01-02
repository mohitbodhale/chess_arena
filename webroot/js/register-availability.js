<?php
/**
 * Real-time username/email availability for the registration form.
 *
 * Debounces input, checks /users/availability and shows inline feedback. The
 * server side (UsersController::register) re-checks regardless, so this is
 * purely an early-warning convenience.
 */
?>
(function () {
    'use strict';

    var form = null;
    Array.prototype.forEach.call(document.querySelectorAll('form'), function (candidate) {
        if (form) {
            return;
        }
        var u = candidate.querySelector('input[name="username"]');
        var e = candidate.querySelector('input[name="email"]');
        if (u && e) {
            form = candidate;
        }
    });
    if (!form) {
        return;
    }

    var username = form.querySelector('input[name="username"]');
    var email = form.querySelector('input[name="email"]');
    if (!username || !email) {
        return;
    }

    var AVAILABILITY_URL = '/users/availability';

    function messageBoxFor(input) {
        var box = input.parentNode.querySelector('.availability-message');
        if (!box) {
            box = document.createElement('div');
            box.className = 'availability-message';
            input.parentNode.appendChild(box);
        }
        return box;
    }

    function setStatus(input, state, text) {
        var box = messageBoxFor(input);
        box.className = 'availability-message' + (state ? ' is-' + state : '');
        box.textContent = text || '';
        input.classList.toggle('is-available', state === 'ok');
        input.classList.toggle('is-taken', state === 'taken');
    }

    var controllers = {
        username: null,
        email: null,
    };

    function check(kind, value, token) {
        var input = kind === 'username' ? username : email;
        if (!value) {
            setStatus(input, '', '');
            return;
        }

        setStatus(input, 'checking', 'Checking availability…');

        var url = AVAILABILITY_URL + '?' + (kind === 'username'
            ? 'username=' + encodeURIComponent(value)
            : 'email=' + encodeURIComponent(value));

        fetch(url, {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        })
            .then(function (response) { return response.json(); })
            .then(function (payload) {
                // Ignore stale responses for a value the user has since changed.
                var current = kind === 'username' ? username.value.trim() : email.value.trim();
                if (current !== value) {
                    return;
                }
                var available = kind === 'username'
                    ? payload.username_available
                    : payload.email_available;
                if (available) {
                    setStatus(input, 'ok', kind === 'username'
                        ? 'Username is available.'
                        : 'Email is available.');
                } else {
                    setStatus(input, 'taken', kind === 'username'
                        ? 'That username is already taken.'
                        : 'That email is already registered.');
                }
            })
            .catch(function () {
                // Network failures must not block the user from trying to register.
                setStatus(input, '', '');
            });
    }

    function schedule(kind, value) {
        if (controllers[kind]) {
            window.clearTimeout(controllers[kind]);
        }
        controllers[kind] = window.setTimeout(function () {
            check(kind, value);
        }, 400);
    }

    username.addEventListener('input', function () {
        schedule('username', username.value.trim());
    });
    username.addEventListener('blur', function () {
        if (controllers.username) {
            window.clearTimeout(controllers.username);
            controllers.username = null;
        }
        check('username', username.value.trim());
    });

    email.addEventListener('input', function () {
        schedule('email', email.value.trim());
    });
    email.addEventListener('blur', function () {
        if (controllers.email) {
            window.clearTimeout(controllers.email);
            controllers.email = null;
        }
        check('email', email.value.trim());
    });
})();
