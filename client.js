// SPDX-License-Identifier: GPL-3.0-or-later
(() => {
    'use strict';
    const text = value => new TextEncoder().encode(value);
    const encode = bytes => btoa(String.fromCharCode(...new Uint8Array(bytes)))
        .replaceAll('/', '_').replaceAll('+', '-').replaceAll('=', '');
    const decode = value => Uint8Array.from(atob(value.replaceAll('_', '/').replaceAll('-', '+')), c => c.charCodeAt(0));
    const prf = {prf: {eval: {first: text('mandatory-passkeys/outer/v1')}}};
    const element = id => document.getElementById('mp-' + id);

    async function request(step, fields = {}) {
        const path = './?_task=' + (element('sign') ? 'login' : 'settings') + '&_action=plugin.mp-' + step;
        const response = await fetch(path, {
            method: 'POST', cache: 'no-store', redirect: 'error',
            body: new URLSearchParams({...fields, _token: rcmail.env.request_token})
        });
        if (response.status === 409) throw Error('Operation conflict');
        if (!response.ok) throw Error('Request rejected: ' + step);
        if (response.status !== 204) return response.json();
    }

    async function outerKey(credential, usage) {
        const result = credential.getClientExtensionResults().prf?.results?.first;
        // Some 1Password extensions return a plain number array (FS-5593).
        // Check every byte before converting so invalid values cannot be truncated.
        let bytes;
        if (Array.isArray(result)) {
            if (result.length !== 32) throw Error('PRF');
            for (const byte of result) {
                if (!Number.isInteger(byte) || byte < 0 || byte > 255) throw Error('PRF');
            }
            bytes = Uint8Array.from(result);
        } else if (ArrayBuffer.isView(result)) {
            bytes = new Uint8Array(result.buffer, result.byteOffset, result.byteLength);
        } else if (result instanceof ArrayBuffer) {
            bytes = new Uint8Array(result);
        }
        if (bytes?.byteLength !== 32) throw Error('PRF');
        try {
            return await crypto.subtle.importKey('raw', bytes, 'AES-GCM', false, [usage]);
        } finally {
            bytes.fill(0);
        }
    }

    async function prove({options, operation}, report) {
        const publicKey = PublicKeyCredential.parseRequestOptionsFromJSON(options);
        publicKey.extensions = prf;
        report?.('Waiting for your passkey…');
        const assertion = await navigator.credentials.get({publicKey});
        report?.('Verifying your passkey…');
        const key = await outerKey(assertion, 'decrypt');
        const {clientDataJSON, authenticatorData, signature, userHandle} = assertion.response;
        const result = await request('assert', {
            operation, credential: assertion.id, client: encode(clientDataJSON), data: encode(authenticatorData),
            signature: encode(signature), handle: userHandle ? encode(userHandle) : ''
        });
        const wrapped = decode(result.wrapped);
        const inner = await crypto.subtle.decrypt({
            name: 'AES-GCM', iv: wrapped.slice(0,12), additionalData: text(result.binding + '/' + assertion.id)
        }, key, wrapped.slice(12));
        return {inner:encode(inner), operation, approval:result.approval};
    }

    async function create({options, binding, inner, operation}, name) {
        const publicKey = PublicKeyCredential.parseCreationOptionsFromJSON(options);
        publicKey.extensions = prf;
        const credential = await navigator.credentials.create({publicKey});
        let source = credential;
        const extension = credential.getClientExtensionResults().prf;
        if (!extension?.results?.first) {
            if (extension?.enabled === false) throw Error('PRF');
            show('Select the passkey you just created to finish protecting this mailbox.');
            source = await navigator.credentials.get({publicKey: {
                rpId: publicKey.rp.id, timeout: 60000, challenge: crypto.getRandomValues(new Uint8Array(32)), userVerification: 'required',
                allowCredentials: [{type: 'public-key', id: credential.rawId}], extensions: prf
            }});
        }
        if (source.id !== credential.id) throw Error('Wrong credential');
        const key = await outerKey(source, 'encrypt');
        const iv = crypto.getRandomValues(new Uint8Array(12));
        const ciphertext = await crypto.subtle.encrypt({
            name: 'AES-GCM', iv, additionalData: text(binding + '/' + credential.id)
        }, key, decode(inner));
        const wrapped = encode([...iv, ...new Uint8Array(ciphertext)]);
        const confirmation = await request('register', {operation, name, wrapped, credential: credential.id,
            client: encode(credential.response.clientDataJSON), attestation: encode(credential.response.attestationObject)});
        return {...confirmation, target:credential.id, name};
    }

    function signIn(proof) {
        const form = document.createElement('form');
        form.method = 'post';
        form.action = './?_task=login&_action=login';
        for (const [name,value] of Object.entries({...proof, _token: rcmail.env.request_token})) {
            form.append(Object.assign(document.createElement('input'), {type:'hidden',name,value}));
        }
        document.body.append(form);
        form.submit();
        form.remove();
    }

    function show(message, failed = false) {
        const status = element('status');
        status.textContent = message;
        status.classList.toggle('mp-error', failed);
        if (failed) element('help').open = true;
        status.scrollIntoView({block:'nearest'});
    }

    function progress(message) {
        element('status').classList.toggle('mp-busy', Boolean(message));
        show(message);
    }

    function loginScreen(busy) {
        element('sign').hidden = busy;
        element('fields').hidden = busy;
        if (!busy) element('status').classList.remove('mp-busy');
    }

    function markStep(list, index) {
        list.querySelectorAll('li').forEach((item, i) => {
            item.classList.toggle('mp-done', i < index);
            if (i === index) item.setAttribute('aria-current','step');
            else item.removeAttribute('aria-current');
        });
    }

    function enrollmentStep(index, title, instructions) {
        loginScreen(true);
        element('progress').hidden = false;
        markStep(element('step'), index);
        element('heading').textContent = title;
        element('instructions').textContent = instructions;
        element('identity').hidden = index !== 0;
        element('secrets').hidden = index !== 1;
        element('cancel').hidden = index === 2;
        element('continue').hidden = true;
        progress('');
        element('heading').focus();
    }

    function clearSecrets() {
        element('password').value = element('invitation').value = '';
    }

    function closeEnrollment() {
        clearSecrets();
        element('mailbox').value = element('name').value = '';
        element('progress').hidden = true;
        element('instructions').textContent = '';
        loginScreen(false);
        element('fields').focus();
    }

    function setupEnrollment() {
        function firstStep() {
            clearSecrets();
            element('help').open = false;
            enrollmentStep(0, 'Set up your passkey',
                'Enter your usual mailbox login and give this passkey a name you’ll recognize. You’ll need your invitation and mailbox password next.');
        }
        element('fields').onclick = element('back').onclick = firstStep;
        element('cancel').onclick = closeEnrollment;
        element('next').onclick = () => {
            for (const id of ['mailbox','name']) {
                if (!element(id).value.trim()) {
                    show(id === 'mailbox' ? 'Enter your mailbox login.' : 'Enter a name for this passkey.');
                    element(id).focus();
                    return;
                }
            }
            enrollmentStep(1, 'Create your passkey',
                'Save “' + element('name').value.trim() + '” for ' + element('mailbox').value.trim()
                + '. Once verified, your invitation is used. Follow the prompts to save the key, then sign in with it.');
        };
        for (const [group, action] of [['identity','next'], ['secrets','enroll']]) {
            element(group).onkeydown = event => {
                if (event.target.tagName === 'INPUT' && event.key === 'Enter' && !event.isComposing) {
                    event.preventDefault();
                    element(action).click();
                }
            };
        }
    }

    function confirmSignIn(options) {
        const next = element('continue');
        const site = options.rpId || location.hostname;
        enrollmentStep(2, 'Passkey saved', 'To open your mailbox, continue within two minutes and choose your new passkey. Approve the sign-in only if the prompt shows ' + site + '.');
        next.hidden = false;
        next.focus();
        return new Promise((resolve, reject) => {
            // The assertion challenge already exists. Keep its server deadline.
            const timer = setTimeout(() => {
                next.onclick = null;
                reject(Error('Sign-in expired'));
            }, Math.min(options.timeout || 120000, 120000));
            next.onclick = () => {
                clearTimeout(timer);
                next.onclick = null;
                next.hidden = true;
                element('heading').textContent = 'Sign in with your new passkey';
                element('instructions').textContent = 'Choose the passkey you just saved and approve the sign-in for ' + site + '.';
                resolve();
            };
        });
    }

    function attach(button, callback) {
        button.addEventListener('click', async event => {
            event.preventDefault();
            button.disabled = true;
            if (!element('sign')) show('Follow your authenticator’s instructions.');
            try {
                await callback();
            } catch (error) {
                let message = 'This step did not finish. Please try again.';
                if (error.message === 'PRF') {
                    message = 'Your passkey provider did not return usable PRF data. Update the extension or use another PRF-capable passkey.';
                } else if (error.message === 'Request rejected: begin') {
                    message = 'Check your mailbox, password and invitation. Invitations are single-use.';
                } else if (error.message === 'Request rejected: assert') {
                    message = 'Webmail could not verify that passkey. Choose a registered key or request a new invitation.';
                } else if (error.name === 'NotAllowedError') {
                    message = 'The passkey prompt timed out or was canceled.';
                } else if (error.name === 'OperationError') {
                    message = 'This passkey could not unlock the mailbox.';
                } else if (error.message === 'Missing name or browser support') {
                    message = 'Enter a passkey name and use a browser that supports WebAuthn.';
                }
                if (error.message === 'Sign-in expired') message = 'The sign-in request expired.';
                if (button.id === 'mp-sign') loginScreen(false);
                if (button.id === 'mp-enroll') closeEnrollment();
                if (button.id === 'mp-enroll' && button.dataset.redeemed) {
                    message += ' Enrollment is incomplete. Request a fresh invitation before trying again.';
                }
                show(message, true);
            } finally {
                button.disabled = false;
            }
        });
    }

    function setupPasskeyManager() {
        const panel = element('flow');
        const overview = element('overview');
        const heading = element('flow-heading');
        const guide = element('flow-guide');
        const name = element('flow-name');
        const next = element('flow-next');
        const cancel = element('flow-cancel');
        const list = panel.querySelector('ol');
        const rows = [...overview.querySelectorAll('tr[data-key]')];
        const keyName = row => row.querySelector('.mp-key-name').textContent;
        let opener, intent, target, original, current, blocked;
        let stage, pending, timer, reviewed;

        function configure(title, labels) {
            element('flow-title').textContent = title;
            list.hidden = !labels.length;
            list.replaceChildren(...labels.map(textContent => Object.assign(document.createElement('li'), {textContent})));
        }

        function render(index, title, instructions, action) {
            stage = index;
            markStep(list, stage);
            heading.textContent = title;
            guide.textContent = instructions;
            element('flow-label').hidden = !(intent === 'rename' && stage === 0 || intent === 'add' && stage === 1);
            next.textContent = action;
            const destructive = intent === 'delete' && stage === 1;
            next.classList.toggle('btn-danger', destructive);
            next.classList.toggle('btn-primary', !destructive);
            cancel.hidden = !blocked && stage === list.childElementCount;
            progress('');
            heading.focus();
        }

        function start() {
            clearTimeout(timer);
            pending = null;
            render(0, 'Verify an existing passkey',
                'Choose a passkey you already use for this mailbox. This confirms it’s you. You’ll stay signed in, then name, save and test your new passkey.',
                'Verify existing passkey');
        }

        function expire() {
            const saved = stage === 2;
            start();
            show(saved
                ? 'Verification expired. The new passkey is inactive. Remove the unfinished entry from your passkey manager before starting again.'
                : 'Setup expired. Verify your existing passkey again to continue.', true);
        }

        function waitForNext(result) {
            pending = result;
            timer = setTimeout(expire, Math.min(result.options.timeout || 120000, 120000));
        }

        function open(button) {
            reviewed = null;
            opener = button;
            intent = button.dataset.op;
            blocked = intent === 'delete' && rows.length === 1;
            overview.hidden = true;
            panel.hidden = false;
            name.setCustomValidity('');
            name.value = '';
            if (intent === 'add') {
                configure('Add a passkey', ['Verify existing', 'Create new', 'Confirm new']);
                return start();
            }

            target = button.closest('tr');
            original = keyName(target);
            current = Boolean(target.querySelector('small'));
            if (intent === 'rename') {
                configure('Rename a passkey', ['Edit name', 'Verify']);
                render(0, 'Choose a new name', 'This changes the name in webmail only. Your passkey manager will keep its own label.', 'Continue');
                name.value = original;
                name.focus();
                name.select();
            } else if (blocked) {
                configure('Delete a passkey', []);
                render(0, 'You can’t delete your last passkey',
                    '“' + original + '” is your only way to sign in. Add and verify another passkey before deleting this one.', 'Add passkey');
            } else {
                configure('Delete a passkey', ['Review', 'Verify']);
                const warning = current ? 'You’ll be signed out of this session and any others using this passkey.'
                    : 'All sessions using this passkey will end. You’ll stay signed in here.';
                render(0, 'Delete “' + original + '”?', warning + ' The copy in your passkey manager will remain.', 'Continue');
            }
        }

        overview.querySelectorAll('[data-op]').forEach(button => button.onclick = () => open(button));

        function reviewChange(label) {
            reviewed = {intent, target:target.dataset.key, original, name:intent === 'rename' ? label : ''};
            if (intent === 'rename') {
                render(1, 'Rename “' + original + '” to “' + label + '”?',
                    'Approve the request with any passkey for this mailbox to save the new name.', 'Verify and rename');
            } else {
                const other = rows.length === 2 ? '“' + keyName(rows.find(row => row !== target)) + '”' : 'another passkey for this mailbox';
                render(1, 'Verify with a different passkey',
                    'Use ' + other + ' to approve deleting “' + original + '”.' + (current ? ' You’ll be signed out.' : ''), 'Verify and delete');
            }
        }

        async function applyChange(change) {
            progress('Preparing to verify your passkey…');
            const proof = await prove(await request('challenge', change), progress);
            progress(intent === 'delete' ? 'Deleting passkey…' : 'Saving the new name…');
            const result = await request('manage', {...change, ...proof});
            if (intent === 'rename') {
                render(2, 'Passkey renamed', '“' + original + '” is now called “' + change.name + '”.', 'Back to passkeys');
            } else if (result.signedOut || current) {
                window.top.location.href = './';
            } else {
                render(2, 'Passkey deleted', '“' + original + '” can no longer sign in to this mailbox.'
                    + (result.cleanupPending ? ' Session data cleanup will retry automatically.' : ''), 'Back to passkeys');
            }
        }

        cancel.onclick = () => {
            clearTimeout(timer);
            pending = reviewed = null;
            panel.hidden = true;
            overview.hidden = false;
            progress('');
            if (intent === 'add' && stage === 2) show('Setup canceled. The new passkey is inactive. You can remove it from your passkey manager.');
            opener.focus();
        };
        name.oninput = () => name.setCustomValidity('');
        name.onkeydown = event => {
            if (event.key === 'Enter' && !event.isComposing) {
                event.preventDefault();
                next.click();
            }
        };
        next.onclick = async () => {
            if (blocked) return open(overview.querySelector('[data-op="add"]'));
            if (stage === list.childElementCount) return location.reload();
            const label = name.value.trim();
            if (!element('flow-label').hidden) {
                name.setCustomValidity(!label ? 'Enter a name for this passkey.'
                    : intent === 'rename' && label === original ? 'Enter a different name.' : '');
                if (!name.reportValidity()) return;
            }
            if (intent !== 'add' && stage === 0) return reviewChange(label);
            clearTimeout(timer);
            next.disabled = cancel.disabled = name.disabled = true;
            try {
                if (intent !== 'add') return await applyChange(reviewed);
                if (stage === 0) {
                    progress('Preparing to verify your existing passkey…');
                    const proof = await prove(await request('challenge', {intent:'add'}), progress);
                    waitForNext(await request('manage', {intent:'add', ...proof}));
                    render(1, 'Where will you save your new passkey?',
                        'Give it a name you’ll recognize. Within two minutes, select Create new passkey and choose another device, security key or password manager. You may be asked to confirm twice.',
                        'Create new passkey');
                } else if (stage === 1) {
                    progress('Save the new passkey when prompted…');
                    const confirmation = await create(pending, label);
                    waitForNext(confirmation);
                    render(2, 'Test your new passkey',
                        '“' + label + '” is saved. Within two minutes, choose the new passkey and approve the request for ' + location.hostname + ' to activate it. Your existing passkeys will keep working.',
                        'Verify new passkey');
                } else {
                    const proof = await prove(pending, progress);
                    const {target, name} = pending;
                    pending = null;
                    progress('Activating your new passkey…');
                    await request('manage', {intent:'activate', target, name, ...proof});
                    render(3, 'Passkey added', 'You can now use “' + name + '” to sign in to this mailbox.', 'Back to passkeys');
                }
            } catch (error) {
                if (error.message === 'Operation conflict') {
                    pending = reviewed = null;
                    render(list.childElementCount, 'Check your passkey list',
                        'This request expired, was already used, or no longer matches your passkeys. Review the list before trying again.',
                        'Back to passkeys');
                    return;
                }
                const failed = stage;
                if (intent === 'add') start();
                else progress('');
                let reason = error.name === 'NotAllowedError' ? 'The prompt was canceled or timed out.'
                    : error.message === 'PRF' ? 'This passkey did not return usable PRF data.'
                    : error.name === 'InvalidStateError' ? 'This provider already has a key for this mailbox. Choose another device or provider.'
                    : 'Could not finish this step.';
                if (failed === 2) reason += ' Check your passkey list before trying again.';
                show(reason, true);
            } finally {
                next.disabled = cancel.disabled = name.disabled = false;
                if (!element('flow-label').hidden) name.focus();
            }
        };
    }

    document.addEventListener('DOMContentLoaded', () => {
        if (element('sign')) {
            attach(element('sign'), async () => {
                loginScreen(true);
                progress('Starting sign-in…');
                const proof = await prove(await request('challenge'), progress);
                progress('Opening your mailbox…');
                signIn(proof);
            });
            setupEnrollment();
            attach(element('enroll'), async () => {
                delete element('enroll').dataset.redeemed;
                const name = element('name').value.trim();
                if (!name || !window.PublicKeyCredential?.parseCreationOptionsFromJSON) throw Error('Missing name or browser support');
                if (!element('invitation').value.trim() || !element('password').value) {
                    show('Enter both your invitation code and mailbox password.');
                    return;
                }
                element('secrets').hidden = element('cancel').hidden = true;
                progress('Checking your invitation and mailbox password…');
                const pending = request('begin', {mailbox:element('mailbox').value.trim(),
                    password:element('password').value, invitation:element('invitation').value.trim()});
                clearSecrets();
                const setup = await pending;
                element('enroll').dataset.redeemed = 'yes';
                progress('Follow the prompt to save your passkey. You’ll sign in with it next.');
                const confirmation = await create(setup, name);
                await confirmSignIn(confirmation.options);
                const proof = await prove(confirmation, progress);
                progress('Opening your mailbox…');
                signIn(proof);
            });
            return;
        }

        // Only actual interaction refreshes the idle timer. Native polling still checks expiry.
        let last = 0;
        function activity(event) {
            if (!event.isTrusted || Date.now()-last < 30000) return;
            last = Date.now();
            request('activity').catch(() => {});
        }
        for (const event of ['keydown','pointerdown','wheel','input']) {
            document.addEventListener(event, activity, {capture:true,passive:true});
        }
        const format = new Intl.DateTimeFormat(undefined, {dateStyle:'medium',timeStyle:'medium'});
        document.querySelectorAll('.mp-list time').forEach(t => t.textContent = format.format(new Date(t.dateTime)));
        if (element('overview')) setupPasskeyManager();
    });
})();
