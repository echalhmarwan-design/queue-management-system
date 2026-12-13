/* Login page JavaScript: fetches a CSRF token, submits via fetch, shows errors. */
(function () {
    'use strict';

    var form = document.getElementById('loginForm');
    var tokenInput = document.getElementById('csrfToken');
    var errorBox = document.getElementById('errorMessage');
    var button = document.getElementById('loginButton');
    var emailInput = document.getElementById('email');
    var passwordInput = document.getElementById('password');

    function setError(message) {
        errorBox.textContent = message || '';
        if (message) {
            errorBox.classList.add('visible');
        } else {
            errorBox.classList.remove('visible');
        }
    }

    function setLoading(loading) {
        button.disabled = loading;
        button.classList.toggle('loading', loading);
        form.setAttribute('aria-busy', loading ? 'true' : 'false');
    }

    function refreshToken() {
        return fetch('login.php?action=csrf', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' },
            cache: 'no-store'
        })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('Could not prepare the login form.');
                }
                return response.json();
            })
            .then(function (data) {
                if (data.redirect && data.logged_in) {
                    window.location.href = data.redirect;
                    return false;
                }
                tokenInput.value = data.csrf_token || '';
                return true;
            });
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        setError('');

        if (!emailInput.value.trim() || !passwordInput.value) {
            setError('Please fill in your email and password.');
            (emailInput.value.trim() ? passwordInput : emailInput).focus();
            return;
        }
        if (!tokenInput.value) {
            refreshToken().then(function (ready) {
                if (ready) {
                    form.requestSubmit();
                }
            }).catch(function (error) {
                setError(error.message);
            });
            return;
        }

        setLoading(true);
        var data = new FormData(form);

        fetch('login.php', {
            method: 'POST',
            body: data,
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' },
            cache: 'no-store'
        })
            .then(function (response) {
                return response.json().catch(function () {
                    return { ok: false, error: 'Unexpected server response. Please try again.' };
                }).then(function (body) {
                    return { status: response.status, body: body };
                });
            })
            .then(function (result) {
                if (result.body.ok) {
                    window.location.href = result.body.redirect || 'index.php';
                    return;
                }
                setError(result.body.error || 'Login failed.');
                if (result.status === 419 || (result.status === 403 && result.body.code === 'csrf')) {
                    refreshToken().catch(function () { /* next submit retries */ });
                }
                passwordInput.value = '';
                passwordInput.focus();
            })
            .catch(function () {
                setError('Network error. Check that Apache and MySQL are running.');
            })
            .finally(function () {
                setLoading(false);
            });
    });

    // Load the token as soon as the page opens; redirect if already logged in.
    refreshToken().catch(function (error) {
        setError(error.message);
    });
}());
