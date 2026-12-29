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
        if (!response.ok) throw Error('Request rejected');
        if (response.status !== 204) return response.json();
    }

    async function outerKey(credential, usage) {
        const bytes = credential.getClientExtensionResults().prf?.results?.first;
        if (!bytes) throw Error('PRF');
        try {
            return await crypto.subtle.importKey('raw', bytes, 'AES-GCM', false, [usage]);
        } finally {
            new Uint8Array(bytes).fill(0);
        }
    }

    async function prove(options) {
        const publicKey = PublicKeyCredential.parseRequestOptionsFromJSON(options);
        publicKey.extensions = prf;
        const assertion = await navigator.credentials.get({publicKey});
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
            if (!extension?.enabled) throw Error('PRF');
            source = await navigator.credentials.get({publicKey: {
                challenge: crypto.getRandomValues(new Uint8Array(32)), userVerification: 'required',
                allowCredentials: [{type: 'public-key', id: credential.rawId}], extensions: prf
            }});
        }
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

    function attach(button, callback) {
        button.addEventListener('click', async event => {
            event.preventDefault();
            button.disabled = true;
            element('status').textContent = 'Follow your authenticator’s instructions.';
            try {
                await callback();
            } catch (error) {
                element('status').textContent = error.message === 'PRF'
                    ? 'This browser or passkey does not support PRF.'
                    : 'Could not complete the request. A redeemed invitation cannot be reused.';
                element('help').open = true;
            } finally {
                button.disabled = false;
            }
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        if (element('sign')) {
            attach(element('sign'), async () => signIn(await prove((await request('challenge')).options)));
            attach(element('enroll'), async () => {
                const name = element('name').value.trim();
                if (!name || !window.PublicKeyCredential?.parseCreationOptionsFromJSON) throw Error('Missing name or browser support');
                const pending = request('begin', {mailbox:element('mailbox').value,
                    password:element('password').value, invitation:element('invitation').value.trim()});
                element('password').value = element('invitation').value = '';
                const {options} = await create(await pending, name);
                element('status').textContent = 'Verify your new passkey to sign in.';
                signIn(await prove(options));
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
        document.querySelectorAll('.mp-list [data-op]').forEach(button => attach(button, async () => {
            const intent = button.dataset.op;
            const target = button.closest('tr')?.dataset.key || '';
            const name = intent==='delete' ? '' : prompt('Passkey name')?.trim();
            element('status').textContent = '';
            if (intent==='delete' ? !confirm('Remove this passkey and end its sessions?') : !name) return;
            const {options} = await request('challenge', {intent,target});
            const result = await request('manage', {inner:await prove(options),name});
            if (intent==='add') {
                const confirmation = await create(result,name);
                await request('manage',{inner:await prove(confirmation.options)});
            }
            if (intent==='delete' && button.closest('tr').querySelector('small')) window.top.location.href = './';
            else location.reload();
        }));
    });
})();
