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

    async function prove(options, report) {
        const publicKey = PublicKeyCredential.parseRequestOptionsFromJSON(options);
        publicKey.extensions = prf;
        report?.('Waiting for your passkey…');
        const assertion = await navigator.credentials.get({publicKey});
        report?.('Verifying your passkey…');
        const key = await outerKey(assertion, 'decrypt');
        const {clientDataJSON, authenticatorData, signature, userHandle} = assertion.response;
        const result = await request('assert', {
            credential: assertion.id, client: encode(clientDataJSON), data: encode(authenticatorData),
            signature: encode(signature), handle: userHandle ? encode(userHandle) : ''
        });
        const wrapped = decode(result.wrapped);
        const inner = await crypto.subtle.decrypt({
            name: 'AES-GCM', iv: wrapped.slice(0,12), additionalData: text(result.binding + '/' + assertion.id)
        }, key, wrapped.slice(12));
        return encode(inner);
    }

    async function create({options, binding, inner}, name) {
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
        return request('register', {name, wrapped, credential: credential.id,
            client: encode(credential.response.clientDataJSON), attestation: encode(credential.response.attestationObject)});
    }

    function signIn(inner) {
        const form = document.createElement('form');
        form.method = 'post';
        form.action = './?_task=login&_action=login';
        for (const [name,value] of Object.entries({inner, _token: rcmail.env.request_token})) {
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

    function enrollmentScreen(active) {
        loginScreen(active);
        element('progress').hidden = !active;
        element('continue').hidden = true;
        if (active) {
            element('step').textContent = 'Step 1 of 2';
            element('heading').textContent = 'Create your passkey';
            element('instructions').textContent = 'Save the passkey in your browser or password manager. You may be asked to confirm it again during setup.';
            element('heading').focus();
        }
    }

    function confirmSignIn(options) {
        const next = element('continue');
        const site = options.rpId || location.hostname;
        progress('');
        element('step').textContent = 'Step 2 of 2';
        element('heading').textContent = 'Passkey saved';
        element('instructions').textContent = 'To open your mailbox, continue within two minutes and choose your new passkey. Approve the sign-in only if the prompt shows ' + site + '.';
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
                if (button.id === 'mp-enroll') enrollmentScreen(false);
                if (button.id === 'mp-enroll' && button.dataset.redeemed) {
                    message += ' Enrollment is incomplete. Request a fresh invitation before trying again.';
                }
                show(message, true);
            } finally {
                button.disabled = false;
            }
        });
    }

    function setupAddPasskey(open) {
        const panel = element('add');
        const overview = element('overview');
        const heading = element('add-heading');
        const guide = element('add-guide');
        const name = element('add-name');
        const next = element('add-next');
        const cancel = element('add-cancel');
        const steps = panel.querySelectorAll('li');
        let stage, pending, timer;

        function render(index, title, instructions, action) {
            stage = index;
            steps.forEach((item, i) => {
                item.classList.toggle('mp-done', i < stage);
                if (i === stage) item.setAttribute('aria-current','step');
                else item.removeAttribute('aria-current');
            });
            heading.textContent = title;
            guide.textContent = instructions;
            element('add-label').hidden = stage !== 1;
            next.textContent = action;
            cancel.hidden = stage === 3;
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

        open.onclick = () => {
            overview.hidden = true;
            panel.hidden = false;
            name.value = '';
            start();
        };
        cancel.onclick = () => {
            clearTimeout(timer);
            pending = null;
            panel.hidden = true;
            overview.hidden = false;
            progress('');
            if (stage === 2) show('Setup canceled. The new passkey is inactive. You can remove it from your passkey manager.');
            open.focus();
        };
        name.oninput = () => name.setCustomValidity('');
        name.onkeydown = event => {
            if (event.key === 'Enter' && !event.isComposing) {
                event.preventDefault();
                next.click();
            }
        };
        next.onclick = async () => {
            if (stage === 3) return location.reload();
            const label = name.value.trim();
            if (stage === 1) {
                name.setCustomValidity(label ? '' : 'Enter a name for this passkey.');
                if (!name.reportValidity()) return;
            }
            clearTimeout(timer);
            next.disabled = cancel.disabled = name.disabled = true;
            try {
                if (stage === 0) {
                    progress('Preparing to verify your existing passkey…');
                    const {options} = await request('challenge', {intent:'add'});
                    const inner = await prove(options, progress);
                    waitForNext(await request('manage', {inner}));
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
                    const inner = await prove(pending.options, progress);
                    pending = null;
                    progress('Activating your new passkey…');
                    await request('manage', {inner});
                    render(3, 'Passkey added', 'You can now use “' + label + '” to sign in to this mailbox.', 'Back to passkeys');
                }
            } catch (error) {
                const failed = stage;
                start();
                let reason = error.name === 'NotAllowedError' ? 'The prompt was canceled or timed out.'
                    : error.message === 'PRF' ? 'This passkey did not return usable PRF data.'
                    : error.name === 'InvalidStateError' ? 'This provider already has a key for this mailbox. Choose another device or provider.'
                    : 'Could not finish this step.';
                if (failed === 2) reason += ' Check your passkey list before trying again.';
                show(reason, true);
            } finally {
                next.disabled = cancel.disabled = name.disabled = false;
                if (stage === 1) name.focus();
            }
        };
    }

    document.addEventListener('DOMContentLoaded', () => {
        if (element('sign')) {
            attach(element('sign'), async () => {
                loginScreen(true);
                progress('Starting sign-in…');
                const {options} = await request('challenge');
                const inner = await prove(options, progress);
                progress('Opening your mailbox…');
                signIn(inner);
            });
            attach(element('enroll'), async () => {
                delete element('enroll').dataset.redeemed;
                const name = element('name').value.trim();
                if (!name || !window.PublicKeyCredential?.parseCreationOptionsFromJSON) throw Error('Missing name or browser support');
                enrollmentScreen(true);
                progress('Checking your invitation and mailbox password…');
                const pending = request('begin', {mailbox:element('mailbox').value,
                    password:element('password').value, invitation:element('invitation').value.trim()});
                element('password').value = element('invitation').value = '';
                const setup = await pending;
                element('enroll').dataset.redeemed = 'yes';
                progress('Follow the prompt to save your passkey. You’ll sign in with it next.');
                const {options} = await create(setup, name);
                await confirmSignIn(options);
                const inner = await prove(options, progress);
                progress('Opening your mailbox…');
                signIn(inner);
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
        const add = document.querySelector('.mp-list [data-op="add"]');
        if (add) setupAddPasskey(add);
        document.querySelectorAll('.mp-list tr [data-op]').forEach(button => attach(button, async () => {
            const intent = button.dataset.op;
            const target = button.closest('tr')?.dataset.key || '';
            const name = intent==='delete' ? '' : prompt('Passkey name')?.trim();
            element('status').textContent = '';
            if (intent==='delete' ? !confirm('Remove this passkey and end its sessions?') : !name) return;
            const {options} = await request('challenge', {intent,target});
            await request('manage', {inner:await prove(options),name});
            if (intent==='delete' && button.closest('tr').querySelector('small')) window.top.location.href = './';
            else location.reload();
        }));
    });
})();
