(function () {
    'use strict';

    var config = window.HOPELINE_SETUP;
    var csrf = config.csrf;
    var step = 1;
    var model = { managers: [], responders: [] };
    var successShown = false;
    var passwordTimer = null;
    var passwordRequest = 0;
    var $ = function (id) { return document.getElementById(id); };

    function normalizePhone(value) {
        value = value.replace(/[\s()-]/g, '');
        if (/^09\d{9}$/.test(value)) return '+63' + value.slice(1);
        if (/^\+639\d{9}$/.test(value)) return value;
        return null;
    }

    function escapeHtml(value) {
        return String(value).replace(/[&<>"']/g, function (char) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char];
        });
    }

    function post(data) {
        data.csrf = csrf;
        var body = new URLSearchParams();
        Object.keys(data).forEach(function (key) {
            var value = data[key];
            if (Array.isArray(value)) {
                value.forEach(function (item, index) {
                    if (item && typeof item === 'object') {
                        Object.keys(item).forEach(function (field) {
                            body.append(key + '[' + index + '][' + field + ']', item[field]);
                        });
                    } else {
                        body.append(key + '[' + index + ']', item);
                    }
                });
            } else {
                body.append(key, value);
            }
        });
        return fetch(location.href, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': csrf },
            body: body.toString(),
            credentials: 'same-origin'
        }).then(function (response) {
            if (response.redirected) {
                location.href = response.url;
                throw new Error('Setup is locked.');
            }
            return response.json();
        });
    }

    function showStep(nextStep) {
        step = nextStep;
        document.querySelectorAll('.setup-step').forEach(function (element) {
            element.hidden = Number(element.dataset.step) !== nextStep;
        });
        $('stepNum').textContent = nextStep;
        $('progress').value = nextStep;
        $('backBtn').textContent = nextStep === 4 ? 'Back / Edit' : 'Back';
        $('nextBtn').textContent = nextStep === 4 ? 'Create account' : 'Next';
        document.querySelectorAll('.step-indicators li').forEach(function (item, index) {
            item.classList.toggle('is-complete', index + 1 < nextStep);
            if (index + 1 === nextStep) item.setAttribute('aria-current', 'step');
            else item.removeAttribute('aria-current');
            item.querySelector('.step-dot').textContent = index + 1 < nextStep ? '✓' : String(index + 1);
        });
        document.querySelectorAll('.setup-error').forEach(function (element) { element.textContent = ''; });
        var activeStep = document.querySelector('.setup-step[data-step="' + nextStep + '"]');
        if (activeStep) {
            activeStep.querySelector('h1').setAttribute('tabindex', '-1');
            activeStep.querySelector('h1').focus({ preventScroll: true });
        }
    }

    function renderPhoneRows(kind, count) {
        var values = model[kind];
        var host = $(kind === 'managers' ? 'managerRows' : 'responderRows');
        while (values.length < count) values.push('');
        values.length = count;
        host.innerHTML = '';
        values.forEach(function (value, index) {
            var displayName = (kind === 'managers' ? 'Manager' : 'Responder') + (index + 1);
            var email = (kind === 'managers' ? 'manager' : 'responder') + (index + 1) + '@hopeline.local';
            var row = document.createElement('div');
            row.className = 'setup-row';
            row.innerHTML = '<p class="account-name">' + displayName + '</p>' +
                '<div class="account-email"><strong>Login email</strong><br>' + email + '</div>' +
                '<div class="account-password"><strong>Password</strong><br><code class="account-password-value">Generating…</code></div>' +
                '<div class="phone-field"><label for="' + kind + index + '">Phone</label><input id="' + kind + index + '" class="phone-input" type="tel" autocomplete="off" placeholder="09171234567 or +639171234567" aria-describedby="err-' + kind + index + '"></div>' +
                '<div class="row-error" id="err-' + kind + index + '" aria-live="polite"></div>';
            host.appendChild(row);
            var passwords = model[kind + 'Passwords'];
            if (passwords && passwords[index]) row.querySelector('.account-password-value').textContent = passwords[index];
            $(kind + index).value = value;
            $(kind + index).addEventListener('input', function () {
                values[index] = this.value;
                validatePhones(step >= 2, step >= 3);
            });
        });
    }

    function schedulePasswordGeneration() {
        var button = $('nextBtn');
        var requestId = ++passwordRequest;
        clearTimeout(passwordTimer);
        button.disabled = true;
        passwordTimer = setTimeout(function () {
            post({ action: 'generate_passwords', manager_count: $('managerCount').value, responder_count: $('responderCount').value })
                .then(function (response) {
                    if (!response.ok) throw new Error(response.error || 'Could not generate account passwords.');
                    if (requestId !== passwordRequest) return;
                    model.managersPasswords = response.managers;
                    model.respondersPasswords = response.responders;
                    [['managers', 'managerRows'], ['responders', 'responderRows']].forEach(function (group) {
                        $(group[1]).querySelectorAll('.account-password-value').forEach(function (password, index) {
                            password.textContent = model[group[0] + 'Passwords'][index] || 'No password needed';
                        });
                    });
                }).catch(function (error) {
                    if (requestId === passwordRequest) $('step' + step + 'Error').textContent = error.message;
                }).finally(function () {
                    if (requestId === passwordRequest) button.disabled = false;
                });
        }, 250);
    }

    function validatePhones(requireManagers, requireResponders) {
        var entries = [{ input: $('adminPhone'), error: $('adminPhoneError'), required: true }];
        ['managers', 'responders'].forEach(function (kind) {
            var required = kind === 'managers' ? requireManagers : requireResponders;
            model[kind].forEach(function (value, index) {
                entries.push({ input: $(kind + index), error: $('err-' + kind + index), required: required });
            });
        });

        var seen = [];
        var valid = true;
        entries.forEach(function (entry) {
            var raw = entry.input.value.trim();
            var normalized = raw ? normalizePhone(raw) : null;
            var message = '';
            if (!raw && entry.required) message = 'Enter a phone number.';
            else if (raw && !normalized) message = 'Enter a valid PH mobile number.';
            else if (normalized && seen.indexOf(normalized) !== -1) message = 'This phone number is already used.';
            if (normalized) seen.push(normalized);
            if (entry.error) entry.error.textContent = message;
            if (message) entry.input.setAttribute('aria-invalid', 'true');
            else entry.input.removeAttribute('aria-invalid');
            if (message && entry.required) valid = false;
        });
        return valid;
    }

    function validateAdmin() {
        var email = $('adminEmail').value.trim();
        var password = $('adminPassword').value;
        var confirmation = $('adminConfirm').value;
        var emailError = /^\S+@\S+\.\S+$/.test(email) ? '' : 'Enter a valid email address.';
        var phoneError = normalizePhone($('adminPhone').value.trim()) ? '' : 'Enter a valid PH mobile number.';
        var passwordError = password.length >= 8 && /[A-Za-z]/.test(password) && /[0-9]/.test(password) ? '' : 'Use at least 8 characters with letters and numbers.';
        var confirmError = password === confirmation ? '' : 'Passwords do not match.';
        [['adminEmail', 'adminEmailError', emailError], ['adminPhone', 'adminPhoneError', phoneError], ['adminPassword', 'adminPasswordError', passwordError], ['adminConfirm', 'adminConfirmError', confirmError]].forEach(function (item) {
            $(item[1]).textContent = item[2];
            if (item[2]) $(item[0]).setAttribute('aria-invalid', 'true');
            else $(item[0]).removeAttribute('aria-invalid');
        });
        $('step1Error').textContent = '';
        return !emailError && !phoneError && !passwordError && !confirmError;
    }

    function accountRows() {
        var rows = [['role', 'name', 'login_email', 'password', 'phone']];
        rows.push(['admin', 'Admin', $('adminEmail').value, $('adminPassword').value, normalizePhone($('adminPhone').value)]);
        model.managers.forEach(function (value, index) {
            rows.push(['Manager (Dispatcher)', 'Manager' + (index + 1), 'manager' + (index + 1) + '@hopeline.local', model.managersPasswords[index], normalizePhone(value)]);
        });
        model.responders.forEach(function (value, index) {
            rows.push(['Responder', 'Responder' + (index + 1), 'responder' + (index + 1) + '@hopeline.local', model.respondersPasswords[index], normalizePhone(value)]);
        });
        return rows;
    }

    function downloadCsv(rows) {
        var csv = rows.map(function (row) {
            return row.map(function (value) { return '"' + String(value).replace(/"/g, '""') + '"'; }).join(',');
        }).join('\r\n');
        var url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
        var link = document.createElement('a');
        link.href = url;
        link.download = 'hopeline-accounts.csv';
        link.click();
        setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
    }

    function renderReview() {
        var html = '<div class="review-group"><h2>Admin</h2><div class="review-row"><strong>Admin</strong><span>' +
            escapeHtml($('adminEmail').value) + ' · ' + escapeHtml(normalizePhone($('adminPhone').value)) +
            '</span></div><div class="review-row"><span class="review-label">Password</span><span class="password-field">' +
            '<input id="reviewAdminPass" type="password" readonly aria-label="Admin password" value="' + escapeHtml($('adminPassword').value) + '">' +
            '<button type="button" class="password-toggle" id="toggleAdminPass" aria-label="Show admin password" aria-pressed="false">Show</button></span></div></div>';

        [['managers', 'Managers (Dispatchers)'], ['responders', 'Responders']].forEach(function (group) {
            var kind = group[0];
            html += '<div class="review-group"><h2>' + group[1] + '</h2>';
            model[kind].forEach(function (value, index) {
                var name = (kind === 'managers' ? 'Manager' : 'Responder') + (index + 1);
                var email = (kind === 'managers' ? 'manager' : 'responder') + (index + 1) + '@hopeline.local';
                var team = kind === 'responders' ? ' leads Team ' + (index + 1) : '';
                html += '<div class="review-row"><strong>' + name + team + '</strong><span>' + email + ' · ' +
                    escapeHtml(normalizePhone(value)) + ' · Password: <code>' +
                    escapeHtml(model[kind + 'Passwords'][index]) + '</code></span></div>';
            });
            if (!model[kind].length) html += '<div>None</div>';
            html += '</div>';
        });
        html += '<button type="button" class="export-review" id="exportReview"><svg class="button-icon" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3v12m-5-5 5 5 5-5M5 17v4h14v-4"/></svg>Export accounts</button>';
        $('review').innerHTML = html;
        $('toggleAdminPass').addEventListener('click', function () {
            var input = $('reviewAdminPass');
            input.type = input.type === 'password' ? 'text' : 'password';
            this.textContent = input.type === 'password' ? 'Show' : 'Hide';
            this.setAttribute('aria-label', input.type === 'password' ? 'Show admin password' : 'Hide admin password');
            this.setAttribute('aria-pressed', input.type === 'text' ? 'true' : 'false');
        });
        $('exportReview').addEventListener('click', function () { downloadCsv(accountRows()); });
    }

    function collectSetup() {
        return {
            action: 'create',
            admin_email: $('adminEmail').value,
            admin_phone: $('adminPhone').value,
            admin_password: $('adminPassword').value,
            admin_confirm: $('adminConfirm').value,
            managers: model.managers.map(function (phone, index) { return { number: index + 1, phone: phone }; }),
            responders: model.responders.map(function (phone, index) { return { number: index + 1, phone: phone }; }),
            manager_passwords: model.managersPasswords || [],
            responder_passwords: model.respondersPasswords || []
        };
    }

    function createAccounts() {
        if (!validateAdmin() || !validatePhones(true, true)) return;
        $('nextBtn').disabled = true;
        post(collectSetup()).then(function (response) {
            if (!response.ok) throw new Error(response.error || 'Could not create accounts.');
            $('wizard').hidden = true;
            $('success').hidden = false;
            successShown = true;
            document.querySelectorAll('input').forEach(function (input) {
                if (['password', 'tel', 'email'].indexOf(input.type) !== -1) input.value = '';
            });
            model = { managers: [], responders: [] };
        }).catch(function (error) {
            $('step4Error').textContent = error.message;
            $('nextBtn').disabled = false;
        });
    }

    function next() {
        if (step === 1) {
            if (!validateAdmin() || !validatePhones(false, false)) return;
            showStep(2);
            return;
        }
        if (step === 2) {
            var managerCount = Number($('managerCount').value);
            if (!Number.isInteger(managerCount) || managerCount < 0 || managerCount > 7) {
                $('managerCount').setAttribute('aria-invalid', 'true');
                $('step2Error').textContent = 'Choose a number from 0 to 7.';
            } else {
                $('managerCount').removeAttribute('aria-invalid');
                if (validatePhones(true, false)) showStep(3);
                else $('step2Error').textContent = 'Fix the highlighted phone numbers.';
            }
            return;
        }
        if (step === 3) {
            var responderCount = Number($('responderCount').value);
            if (!Number.isInteger(responderCount) || responderCount < 0 || responderCount > 15) {
                $('responderCount').setAttribute('aria-invalid', 'true');
                $('step3Error').textContent = 'Choose a number from 0 to 15.';
                return;
            }
            $('responderCount').removeAttribute('aria-invalid');
            if (!validatePhones(true, true)) {
                $('step3Error').textContent = 'Fix the highlighted phone numbers.';
                return;
            }
            if (model.managersPasswords && model.respondersPasswords &&
                model.managersPasswords.length === Number($('managerCount').value) &&
                model.respondersPasswords.length === responderCount) {
                showStep(4);
                renderReview();
                return;
            }
            post({ action: 'generate_passwords', manager_count: $('managerCount').value, responder_count: $('responderCount').value })
                .then(function (response) {
                    if (!response.ok) throw new Error(response.error || 'Could not generate account passwords.');
                    model.managersPasswords = response.managers;
                    model.respondersPasswords = response.responders;
                    showStep(4);
                    renderReview();
                }).catch(function (error) { $('step3Error').textContent = error.message; });
            return;
        }
        createAccounts();
    }

    function verifySetupKey() {
        var button = $('startBtn');
        var input = $('setupKey');
        if (button.disabled) return;
        button.disabled = true;
        button.innerHTML = '<span class="button-spinner" aria-hidden="true"></span>Checking...';
        $('welcomeError').textContent = '';
        input.removeAttribute('aria-invalid');
        post({ action: 'verify_key', setup_key: input.value }).then(function (response) {
            if (!response.ok) throw new Error(response.error || 'The setup key is incorrect or not configured.');
            $('welcome').hidden = true;
            $('wizard').hidden = false;
            input.value = '';
            showStep(1);
        }).catch(function (error) {
            $('welcomeError').textContent = error.message;
            input.setAttribute('aria-invalid', 'true');
        }).finally(function () {
            button.disabled = false;
            button.textContent = 'Start Now';
        });
    }
    $('startBtn').addEventListener('click', verifySetupKey);
    $('setupKey').addEventListener('keydown', function (event) {
        if (event.key === 'Enter') { event.preventDefault(); verifySetupKey(); }
    });
    $('toggleSetupKey').addEventListener('click', function () {
        var input = $('setupKey');
        input.type = input.type === 'password' ? 'text' : 'password';
        this.setAttribute('aria-label', input.type === 'password' ? 'Show setup key' : 'Hide setup key');
        this.setAttribute('aria-pressed', input.type === 'text' ? 'true' : 'false');
    });
    document.querySelectorAll('[data-password-target]').forEach(function (button) {
        button.addEventListener('click', function () {
            var input = $(this.dataset.passwordTarget);
            input.type = input.type === 'password' ? 'text' : 'password';
            this.textContent = input.type === 'password' ? 'Show' : 'Hide';
            this.setAttribute('aria-label', (input.id === 'adminConfirm' ? 'Confirm password' : 'Admin password') + (input.type === 'password' ? ' hidden; show' : ' visible; hide'));
            this.setAttribute('aria-pressed', input.type === 'text' ? 'true' : 'false');
        });
    });
    $('backBtn').addEventListener('click', function () {
        if (step === 1) {
            $('wizard').hidden = true;
            $('welcome').hidden = false;
        } else {
            showStep(step - 1);
        }
    });
    $('nextBtn').addEventListener('click', next);
    $('managerCount').addEventListener('input', function () {
        model.managersPasswords = null;
        renderPhoneRows('managers', Math.max(0, Math.min(7, Number(this.value) || 0)));
        schedulePasswordGeneration();
    });
    $('responderCount').addEventListener('input', function () {
        model.respondersPasswords = null;
        renderPhoneRows('responders', Math.max(0, Math.min(15, Number(this.value) || 0)));
        schedulePasswordGeneration();
    });
    $('closeSuccess').addEventListener('click', function () {
        post({ action: 'clear_success' }).finally(function () { location.href = config.loginUrl; });
    });
    window.addEventListener('pagehide', function () {
        model = { managers: [], responders: [] };
        if (successShown && navigator.sendBeacon) {
            navigator.sendBeacon(location.href, new URLSearchParams({ csrf: csrf, action: 'clear_success' }));
        }
    });

    renderPhoneRows('managers', 0);
    renderPhoneRows('responders', 0);
})();
