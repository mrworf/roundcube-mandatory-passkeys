// SPDX-License-Identifier: GPL-3.0-or-later
import {chromium} from 'playwright';
import {execFileSync} from 'node:child_process';
import {writeFileSync,unlinkSync,renameSync} from 'node:fs';
import assert from 'node:assert/strict';
const origin='https://localhost:8943';
const compose=(...args)=>execFileSync('docker',['compose','-f','integration.yaml','exec','-T',...args],{encoding:'utf8'}).trim();
const issue=user=>stack(['run','--rm','-T','--no-deps','admin','enroll',user+'@example.org']).toString().trim();
const cleanup=()=>stack(['run','--rm','-T','--no-deps','--entrypoint','php','cleanup','plugins/passkeys/bin/passkeys.php','cleanup']);
const sql=query=>compose('db','psql','-U','postgres','-d','roundcube','-Atc',query);
const stack=(args,env={})=>execFileSync('docker',['compose','-f','integration.yaml',...args],
    {env:{...process.env,...env},stdio:'pipe'});
const browser=await chromium.launch({executablePath:process.env.CHROME_BIN});
async function client(prf=true, format='native') {
    const context=await browser.newContext({ignoreHTTPSErrors:true,timezoneId:'Pacific/Auckland'});
    // Reproduce the shape reported for 1Password FS-5593 without
    // exporting any PRF bytes outside of the browser.
    if (format !== 'native') await context.addInitScript(format => {
        const api = PublicKeyCredential.prototype;
        const read = api.getClientExtensionResults;
        api.getClientExtensionResults = function () {
            const extensions = read.call(this);
            if (format === 'get-only' && this.response instanceof AuthenticatorAttestationResponse) {
                delete extensions.prf;
            } else if (extensions.prf?.results?.first) {
                const bytes = Array.from(new Uint8Array(extensions.prf.results.first));
                extensions.prf.results.first = format === 'invalid' ? [...bytes.slice(1), 256] : bytes;
            }
            return extensions;
        };
    }, format);
    const page=await context.newPage();
    page.setDefaultTimeout(8000);
    const cdp=await context.newCDPSession(page);
    await cdp.send('WebAuthn.enable');
    const {authenticatorId}=await cdp.send('WebAuthn.addVirtualAuthenticator',{options:{
        protocol:'ctap2',ctap2Version:'ctap2_1',transport:'internal',hasResidentKey:true,
        hasUserVerification:true,isUserVerified:true,hasPrf:prf,automaticPresenceSimulation:true
    }});
    page.on('pageerror',e=>console.log('Error',e.message));
    const logins=[];
    page.on('response',r=>{
        if(r.url().endsWith('action=login') && r.status()===302) logins.push(Object.keys(r.request().postDataJSON()).sort().join(','));
    });
    page.on('response',r=>{if(r.url().includes('plugin.mp-'))console.log(r.url().split('plugin.mp-')[1],r.status())});
    await page.goto(origin);
    return {page,cdp,authenticatorId,logins};
}
async function fill({page},user,password,token=issue(user)) {
    await page.click('#mp-fields');
    const step=page.locator('#mp-step [aria-current=step]');
    assert.equal(await step.innerText(),'Mailbox');
    await page.fill('#mp-mailbox',user+'@example.org');
    await page.fill('#mp-name',user+' main');
    await page.click('#mp-next');
    assert.equal(await step.innerText(),'Create');
    await page.fill('#mp-invitation',token);
    await page.fill('#mp-password',password);
    await page.click('#mp-enroll');
}
async function enroll(client,user,password) {
    const {page}=client;
    await fill(client,user,password);
    await page.locator('#mp-continue').waitFor();
    assert.equal(await page.locator('#mp-step [aria-current=step]').innerText(),'Sign in');
    for (const id of ['invitation','password']) assert.equal(await page.inputValue('#mp-'+id),'');
    assert.equal(await page.locator('#mp-heading').innerText(),'Passkey saved');
    assert.match(await page.locator('#mp-instructions').innerText(),/localhost/);
    assert.equal(await page.locator('#mp-fields').isVisible(),false);
    assert.equal(await page.locator('#mp-sign').isVisible(),false);
    assert.equal(client.logins.length,0);
    await page.click('#mp-continue');
    await page.waitForURL(/_task=mail/);
    console.log('PASS enrolled and signed in',user);
}
try {
    const health=await browser.newContext({ignoreHTTPSErrors:true});
    const count=()=>Number(compose('cache','redis-cli','dbsize'));
    assert.match(compose('cache','redis-cli','config','get','maxmemory-policy'),/noeviction/);
    assert.ok(Number(compose('cache','redis-cli','config','get','maxmemory').split('\n').at(-1))>0);
    const initial=count();
    for(let i=0;i<5;i++){
        const res=await health.request.get(origin+'/static.php/plugins/passkeys/style.css');
        assert.equal(res.status(),200);
        assert.ok(!res.headers()['set-cookie']);
    }
    assert.ok(count()<=initial);
    await health.close();
    console.log('PASS readiness creates no sessions or cookies on static requests');
    assert.equal(compose('web','stat','-c','%a:%U:%G','config/config.docker.inc.php'),'640:root:www-data');
    compose('web','sh','-c','! grep -Fqf /run/mp/web-password config/config.docker.inc.php');
    assert.equal(compose('web','stat','-c','%a:%U:%G','/run/mp/web-password'),'440:root:www-data');
    assert.equal(sql("SELECT count(*) FROM pg_roles WHERE rolname IN ('mp_web','mp_admin','mp_cleanup_worker') AND NOT (rolsuper OR rolcreatedb OR rolcreaterole OR rolbypassrls)"),'3');
    console.log('PASS protected generated config, isolated secret and non-privileged runtime roles');
    const status=async()=> (await fetchWithBrowser()).status();
    const unsupported=await client(false);
    const fetchWithBrowser=()=>unsupported.page.request.get(origin);
    const check=unsupported.page;
    assert.equal(await check.locator('#mp-help a').count(),2);
    const help=check.locator('#mp-help summary');
    const positions=()=>check.locator('#logo, #mp-sign, #mp-fields, #mp-help summary').evaluateAll(
        nodes=>nodes.map(node=>{const {x,y}=node.getBoundingClientRect(); return [x,y]}));
    const desktop=check.viewportSize();
    for (const size of [{width:375,height:480},desktop]) {
        await check.setViewportSize(size);
        const closed=await positions();
        await help.click();
        assert.ok((await check.locator('#mp-help').innerText()).includes('Help for test users'));
        assert.deepEqual(await positions(),closed);
        await help.click();
        assert.deepEqual(await positions(),closed);
    }
    console.log('PASS opening and closing help keeps login controls in place on small and desktop screens');
    const tryPost=(page,action,fields={})=>page.evaluate(async ({action,fields})=>{
        const r=await fetch('./?_task='+rcmail.env.task+'&_action='+action,{
            method:'POST',body:new URLSearchParams({_token:rcmail.env.request_token,...fields})});
        return r.status;
    },{action,fields});
    assert.equal(await tryPost(check,'login',{_user:'lee@example.org',_pass:'orchid'}),403);
    assert.equal(await tryPost(check,'plugin.mp-challenge',{_token:'invalid'}),403);
    await check.click('#mp-fields');
    await check.fill('#mp-mailbox','lee@example.org');
    await check.fill('#mp-name','  ');
    await check.click('#mp-next');
    assert.ok(await check.locator('#mp-identity').isVisible());
    await check.fill('#mp-name','First key');
    await check.press('#mp-name','Enter');
    await check.fill('#mp-invitation','unused');
    await check.fill('#mp-password','unused');
    await check.click('#mp-back');
    assert.equal(await check.inputValue('#mp-name'),'First key');
    await check.click('#mp-next');
    for (const id of ['invitation','password']) assert.equal(await check.inputValue('#mp-'+id),'');
    await check.click('#mp-cancel');
    assert.ok(await check.locator('#mp-sign').isVisible());
    assert.equal(await check.inputValue('#mp-mailbox'),'');
    console.log('PASS enrollment wizard validation, keyboard, back, secret clearing and cancel');
    const previous=issue('lee');
    const replacement=issue('lee');
    assert.equal(await tryPost(check,'plugin.mp-begin',{
        mailbox:'lee@example.org',password:'orchid',invitation:previous
    }),403);
    const accepted=check.waitForResponse(r=>r.url().endsWith('plugin.mp-begin'));
    await fill(unsupported,'lee','orchid',replacement);
    assert.equal((await accepted).status(),200);
    console.log('PASS reissuing an invitation rejects the old code and accepts the new one');
    await check.waitForFunction(()=>document.querySelector('#mp-status').textContent.includes('PRF'));
    console.log('PASS help, password denial, invalid CSRF and unsupported PRF');
    assert.ok(await check.locator('#mp-status').isVisible());
    assert.equal(await check.locator('.mp input[data-1p-ignore][autocomplete=off]').count(),4);
    const malformed=await client(true,'invalid');
    await fill(malformed,'lee','orchid');
    await malformed.page.locator('#mp-status.mp-error').waitFor();
    assert.match(await malformed.page.locator('#mp-status').textContent(),/PRF/);
    assert.equal(malformed.logins.length,0);
    console.log('PASS invalid PRF bytes rejected with visible recovery guidance');
    const lee=await client(true,'array');
    const sensitive = [];
    lee.page.on('request',r=>{
        if (r.url().includes('plugin.mp-begin')) sensitive.push(r.postDataJSON().invitation);
        if (r.url().endsWith('_action=login')) sensitive.push(r.postDataJSON().inner);
    });
    let registered=false;
    await lee.page.route('**/*plugin.mp-assert',async route=>{
        const result=await lee.page.request.get(origin+'/?_task=mail');
        registered=(await result.text()).includes('id="mp-sign"');
        await route.continue();
    },{times:1});
    await enroll(lee,'lee','orchid');
    assert.ok(registered,'registration must not authorize mail');
    assert.deepEqual(lee.logins,['_token,approval,inner,operation']);
    const page=lee.page;
    const cookies=await page.context().cookies();
    assert.ok(cookies.filter(c=>c.name.startsWith('roundcube')).every(c=>c.httpOnly && c.secure && c.sameSite==='Strict'));
    console.log('PASS registration alone denied, native cookies and passwordless login fields');
    const preflight = ['web','php','plugins/passkeys/bin/passkeys.php','check-identities'];
    assert.equal(compose(...preflight),'');
    const previousGeneration = sql('SELECT sum(generation) FROM mp_account');
    const changedPolicy = ['exec','-T','-e','MAILBOX_FORMAT=local', ...preflight];
    assert.throws(() => stack(changedPolicy), error => error.status === 1
        && error.stderr.includes('profile ') && error.stderr.includes('account ')
        && !error.stderr.includes('lee@example.org'));
    assert.throws(() => stack(['exec','-T','-e','LOGIN_LC=', ...preflight]),
        error => error.status === 2 && !error.stdout.length);
    assert.throws(() => stack(['run','--rm','-T','--no-deps','-e','LOGIN_LC=invalid','admin',
        'enroll','lee@example.org']), error => error.status === 2 && !error.stdout.length);
    assert.equal(sql('SELECT sum(generation) FROM mp_account'),previousGeneration);
    console.log('PASS read-only identity preflight and rejection of invalid web and admin settings');
    const snapshot=compose('db','pg_dump','-U','postgres','-d','roundcube','--data-only','-t','mp_*');
    const logs=stack(['logs','web','gateway']).toString();
    assert.equal(sensitive.length,2);
    assert.ok(['orchid',...sensitive].every(value=>value && !snapshot.includes(value) && !logs.includes(value)));
    console.log('PASS plugin data dump and HTTP logs exclude test password, invitation and intermediate');
    console.log('PASS 1Password-style array PRF on create and get');
    const fallback=await client(true,'get-only');
    await enroll(fallback,'sam','peach');
    console.log('PASS PRF retrieved in separate prompt when creation omits extension');
    const sam=await client();
    await enroll(sam,'sam','peach');
    const sent=await page.evaluate(async()=>{
        const compose=await fetch('./?_task=mail&_action=compose');
        const id=new URL(compose.url).searchParams.get('_id');
        const form=new FormData();
        form.append('_token',rcmail.env.request_token);
        form.append('_attachments[]',new File(['enclosed sample'],'sample.txt',{type:'text/plain'}));
        const upload=await fetch('./?_task=mail&_action=upload&_id='+id+'&_uploadid=1',{method:'POST',body:form});
        if(!(await upload.text()).includes('add2attachment_list')) throw Error('Upload failed');
        const response=await fetch('./?_task=mail&_action=send',{method:'POST',body:new URLSearchParams({
            _token:rcmail.env.request_token,_id:id,_from:'lee@example.org',_to:'sam@example.org',_subject:'Lab message',
            _message:'Automated GreenMail delivery',_is_html:0,_framed:1
        })});
        return (await response.text()).includes('sent_successfully');
    });
    assert.ok(sent);
    await sam.page.reload();
    await sam.page.getByText('Lab message',{exact:false}).first().waitFor();
    const uid=await sam.page.locator('#messagelist tbody tr').first().getAttribute('id');
    const path='/?_task=mail&_action=get&_mbox=INBOX&_uid='+Buffer.from(uid.slice(6),'base64url').toString()+'&_part=2';
    const attachment=await sam.page.evaluate(async path=>(await fetch(path)).text(),path);
    assert.ok(attachment.includes('enclosed sample'), 'attachment download '+uid+' '+attachment.slice(0,80));
    console.log('PASS native SMTP and IMAP delivery including attachment');
    await page.goto(origin+'/?_task=settings');
    await page.locator('a[href*=passkeys]').click();
    await page.waitForURL(/plugin.passkeys/);
    await page.locator('.mp-list').waitFor();
    await page.waitForFunction(()=>!!document.querySelector('time').textContent);
    console.log('PASS native Settings navigation');
    await page.goto(origin+'/?_task=settings&_action=plugin.passkeys');
    await page.locator('.mp-list').waitFor();
    const localTime=await page.locator('time').last().evaluate(t=>new Intl.DateTimeFormat(undefined,{dateStyle:'medium',timeStyle:'medium',timeZone:'Pacific/Auckland'}).format(new Date(t.dateTime))===t.textContent);
    assert.ok(localTime);
    assert.match(await page.locator('tr[data-key] td').nth(3).innerText(),/^\d+\./);
    const only=await page.locator('[data-key]').getAttribute('data-key');
    assert.equal(await tryPost(page,'plugin.mp-challenge',{intent:'delete',target:only,original:'lee main'}),403);
    console.log('PASS local timestamp, IP, server rejects last-key deletion');
    const add = page.locator('[data-op=add]');
    const next = page.locator('#mp-flow-next');
    const label = page.locator('#mp-flow-name');
    const stage = page.locator('#mp-flow [aria-current=step]');
    const guide = page.locator('#mp-flow-guide');
    const cancel = page.locator('#mp-flow-cancel');
    await page.click('[data-op=delete]');
    await page.getByText('You can’t delete your last passkey').waitFor();
    assert.match(await guide.innerText(),/lee main/);
    await next.click();
    assert.equal(await stage.textContent(),'Verify existing');
    await cancel.click();
    console.log('PASS last-key explanation and shortcut to add');
    await page.click('[data-op=rename]');
    assert.equal(await label.inputValue(),'lee main');
    await label.fill('  ');
    await next.click();
    assert.ok(await label.evaluate(el=>!el.validity.valid));
    await label.fill('Spare');
    await next.click();
    await page.getByText('Rename “lee main” to “Spare”?').waitFor();
    await cancel.click();
    await page.click('[data-op=rename]');
    assert.equal(await label.inputValue(),'lee main');
    await label.fill('Spare');
    await next.click();
    await page.getByRole('button',{name:'Verify and rename'}).click();
    await page.getByText('Passkey renamed',{exact:true}).waitFor();
    await next.click();
    await page.locator('.mp-key-name',{hasText:'Spare'}).waitFor();
    console.log('PASS guided rename, validation and cancellation');
    async function switchDeviceAfterVerification() {
        await page.route('**/*plugin.mp-manage',async route=>{
            const response=await route.fetch();
            await lee.cdp.send('WebAuthn.setAutomaticPresenceSimulation',{authenticatorId:lee.authenticatorId,enabled:false});
            ({authenticatorId:lee.authenticatorId}=await lee.cdp.send('WebAuthn.addVirtualAuthenticator',{options:{
                protocol:'ctap2',ctap2Version:'ctap2_1',transport:'usb',hasResidentKey:true,
                hasUserVerification:true,isUserVerified:true,hasPrf:true,automaticPresenceSimulation:true
            }}));
            await route.fulfill({response});
        },{times:1});
    }
    await switchDeviceAfterVerification();
    await add.click();
    assert.equal(await stage.textContent(),'Verify existing');
    assert.ok(!await label.isVisible());
    await page.click('#mp-flow-cancel');
    assert.ok(await add.isVisible());
    await add.click();
    await next.click();
    await label.waitFor();
    assert.equal(await stage.textContent(),'Create new');
    await label.fill('   ');
    await next.click();
    assert.ok(await label.evaluate(el=>!el.validity.valid));
    await label.fill('Travel key');
    await next.click();
    await page.getByRole('button',{name:'Verify new passkey'}).waitFor();
    assert.equal(await stage.textContent(),'Confirm new');
    assert.match(await page.locator('#mp-flow-guide').innerText(),/Travel key/);
    assert.equal(compose('db','psql','-U','postgres','-d','roundcube','-Atc',
        "SELECT count(*) FROM mp_credential JOIN mp_account ON account_id=id WHERE mailbox='lee@example.org' AND verified"),'1');
    await next.click();
    await page.getByText('Passkey added',{exact:true}).waitFor();
    await next.click();
    await page.locator('[data-key]').nth(1).waitFor();
    assert.match(await page.locator('.mp-list table').innerText(),/Travel key/);
    console.log('PASS guided add, cancel, name validation and pending key isolation');
    console.log('PASS additional key activation');
    // Both tabs share Roundcube cookies. Chromium's virtual authenticator belongs
    // to the first tab, so the popup asks its same-origin opener for the prompt.
    const popup = page.waitForEvent('popup');
    await page.evaluate(()=>{ window.open(location.href, '_blank'); });
    const tab = await popup;
    tab.setDefaultTimeout(8000);
    await tab.locator('[data-key]').nth(1).waitFor();
    const shareDevice=()=>{
        navigator.credentials.get = options => window.opener.navigator.credentials.get(options);
    };
    await tab.addInitScript(shareDevice);
    await tab.evaluate(shareDevice);

    const manage = 'plugin.mp-manage';
    const names = () => sql("SELECT name FROM mp_credential k JOIN mp_account a ON k.account_id=a.id WHERE a.mailbox='lee@example.org' AND verified ORDER BY created_at");
    async function reviewRename(view, original, name) {
        await view.locator('tr[data-key]',{hasText:original}).locator('[data-op=rename]').click();
        await view.fill('#mp-flow-name',name);
        await view.click('#mp-flow-next');
    }
    async function pendingRename(view, original, name) {
        await reviewRename(view,original,name);
        let resume;
        const gate = new Promise(resolve=>{ resume=resolve; });
        await view.route('**/*'+manage,async route=>{
            if (await gate) await route.continue();
            else await route.abort();
        },{times:1});
        const request=view.waitForRequest(r=>r.url().endsWith(manage));
        await view.getByRole('button',{name:'Verify and rename'}).click();
        const fields=(await request).postDataJSON();
        assert.equal(fields.original,original);
        assert.equal(fields.name,name);
        assert.ok(/^[0-9a-f]{32}$/.test(fields.operation));
        assert.ok(fields.approval);
        return {fields,abort:()=>resume(false),finish:async (status=200)=>{
            const response=view.waitForResponse(r=>r.url().endsWith(manage));
            resume(true);
            assert.equal((await response).status(),status);
            await view.getByText(status===200?'Passkey renamed':'Check your passkey list',{exact:true}).waitFor();
        }};
    }

    // Start a second challenge before the first signed response reaches PHP.
    let releaseAssertion;
    const paused=new Promise(resolve=>{ releaseAssertion=resolve; });
    await page.route('**/*plugin.mp-assert',async route=>{
        await paused;
        await route.continue();
    },{times:1});
    const signing=page.waitForRequest(r=>r.url().endsWith('plugin.mp-assert'));
    const waitingDesk=pendingRename(page,'Spare','Desk key');
    const firstAssertion=(await signing).postDataJSON();
    await reviewRename(tab,'Travel key','Canceled');
    await tab.evaluate(()=>{
        const get=navigator.credentials.get;
        navigator.credentials.get=()=>{
            navigator.credentials.get=get;
            return Promise.reject(new DOMException('Canceled','NotAllowedError'));
        };
    });
    const prompt=tab.waitForResponse(r=>r.url().endsWith('plugin.mp-challenge'));
    await tab.click('#mp-flow-next');
    await tab.locator('#mp-status.mp-error').filter({hasText:'canceled'}).waitFor();
    await tab.click('#mp-flow-cancel');
    const canceled=await (await prompt).json();
    assert.equal(await tryPost(tab,'plugin.mp-assert',{...firstAssertion,operation:canceled.operation}),409);
    releaseAssertion();
    const desk=await waitingDesk;
    console.log('PASS overlapping challenges survive cancellation and reject a mismatched operation');
    const backup=await pendingRename(tab,'Travel key','Backup key');
    assert.notEqual(backup.fields.operation,desk.fields.operation);
    assert.ok(backup.fields.approval!==desk.fields.approval);
    for (const changed of [
        {operation:backup.fields.operation},{approval:backup.fields.approval},{operation:''},
        {name:'Changed after review'},{target:backup.fields.target},{intent:'delete'},{original:'Old name'}
    ]) {
        assert.equal(await tryPost(page,manage,{...desk.fields,...changed}),409);
    }
    const {_token,...otherSession}=desk.fields;
    assert.equal(await tryPost(sam.page,manage,otherSession),409);
    assert.equal(names(),'Spare\nTravel key');
    await desk.finish();
    assert.equal(names(),'Desk key\nTravel key');
    assert.equal(await tryPost(page,manage,desk.fields),409);
    await backup.finish();
    assert.equal(names(),'Desk key\nBackup key');
    console.log('PASS two tabs rename separate keys despite cancellation and interleaved approvals');
    console.log('PASS mismatched actions, names, keys, sessions and receipts preserve both approvals and duplicates fail');
    sensitive.push(desk.fields.approval,backup.fields.approval);
    await page.reload();
    await tab.reload();
    const stale=await pendingRename(page,'Desk key','Older change');
    const latest=await pendingRename(tab,'Desk key','Spare');
    await latest.finish();
    await stale.finish(409);
    assert.equal(names(),'Spare\nBackup key');
    await tab.close();
    await next.click();
    await page.locator('.mp-key-name',{hasText:'Spare'}).waitFor();
    console.log('PASS a stale rename cannot overwrite a newer change to the same key');

    const expired=await pendingRename(page,'Spare','Expired change');
    const releases=compose('cache','redis-cli','--scan','--pattern','mp:release:*').split('\n');
    assert.equal(releases.length,1);
    const ttl=Number(compose('cache','redis-cli','TTL',releases[0]));
    assert.ok(ttl>0 && ttl<=30);
    assert.equal(compose('cache','redis-cli','PEXPIRE',releases[0],'1'),'1');
    await expired.finish(409);
    assert.equal(names(),'Spare\nBackup key');
    console.log('PASS an expired approval returns a clear conflict and leaves the passkey unchanged');
    const firstCookies=await page.context().cookies();
    await page.context().clearCookies();
    await page.goto(origin);
    const progress=page.locator('#mp-status.mp-busy');
    await page.evaluate(()=>{
        navigator.credentials.get=()=>{
            delete navigator.credentials.get;
            return new Promise((resolve,reject)=>{
                window.cancelPrompt=()=>reject(new DOMException('Canceled','NotAllowedError'));
            });
        };
    });
    await page.click('#mp-sign');
    await progress.filter({hasText:'Waiting for your passkey'}).waitFor();
    assert.equal(await progress.evaluate(el=>getComputedStyle(el,'::before').animationName),'mp-spin');
    await page.evaluate(()=>window.cancelPrompt());
    await page.locator('#mp-status.mp-error').filter({hasText:'canceled'}).waitFor();
    assert.ok(await page.locator('#mp-sign').isVisible());
    console.log('PASS prompt spinner and cancellation');

    await page.route('**/*plugin.mp-challenge',route=>route.fulfill({status:403}),{times:1});
    await page.click('#mp-sign');
    await page.locator('#mp-status.mp-error').waitFor();
    assert.ok(await page.locator('#mp-sign').isEnabled());
    assert.equal(await progress.count(),0);
    let release;
    const pause=new Promise(resolve=>{release=resolve});
    await page.route('**/*plugin.mp-assert',async route=>{await pause; await route.continue()},{times:1});
    await page.click('#mp-sign');
    await progress.filter({hasText:'Verifying your passkey'}).waitFor();
    assert.equal(await page.locator('#mp-sign').isVisible(),false);
    assert.equal(await page.locator('#mp-fields').isVisible(),false);
    release();
    await page.waitForURL(/_task=mail/);
    console.log('PASS sign-in progress, recovery and repeat login with spare');
    await page.goto(origin+'/?_task=settings&_action=plugin.passkeys');
    await page.locator('tr[data-key]',{hasText:'Backup key'}).locator('[data-op=delete]').click();
    assert.match(await guide.innerText(),/You’ll be signed out/);
    await next.click();
    assert.match(await guide.innerText(),/Use “Spare”/);
    await cancel.click();
    await page.locator('tr[data-key]',{hasText:'Spare'}).locator('[data-op=delete]').click();
    assert.match(await guide.innerText(),/stay signed in/);
    await next.click();
    assert.match(await guide.innerText(),/Use “Backup key” to approve deleting “Spare”/);
    // A fixture-only DB rule interrupts the immediate purge after deletion commits.
    sql("REVOKE DELETE ON mp_cleanup FROM mp_web");
    try {
        await page.getByRole('button',{name:'Verify and delete'}).click();
        await page.getByText('Passkey deleted',{exact:true}).waitFor();
        assert.match(await guide.innerText(),/retry automatically/);
        assert.equal(sql('SELECT count(*) FROM mp_cleanup WHERE credential_ref IS NOT NULL'),'1');
    } finally {
        sql('GRANT DELETE ON mp_cleanup TO mp_web');
    }
    cleanup();
    assert.equal(sql('SELECT count(*) FROM mp_cleanup'),'0');
    assert.equal(sql(`SELECT count(*) FROM mp_audit d
        JOIN mp_audit p USING(operation_id) JOIN mp_audit f USING(operation_id) JOIN mp_audit c USING(operation_id)
        WHERE d.id=(SELECT max(id) FROM mp_audit WHERE event='delete') AND d.authorizer_ref<>d.credential_ref AND d.client_ip IS NOT NULL
          AND p.event='cleanup' AND p.outcome='pending' AND f.outcome='failure'
          AND c.event='cleanup' AND c.outcome='success' AND c.removed_sessions=1`),'1');
    console.log('PASS committed deletion survives immediate cleanup failure with linked audit and worker retry');
    await next.click();
    await page.locator('[data-key]').nth(1).waitFor({state:'detached'});
    await page.click('[data-op=delete]');
    await page.getByText('You can’t delete your last passkey').waitFor();
    assert.match(await guide.innerText(),/Backup key/);
    await cancel.click();
    console.log('PASS guided deletion, session warning, cancellation and last-key guard');
    const old=await browser.newContext({ignoreHTTPSErrors:true});
    await old.addCookies(firstCookies);
    assert.ok((await (await old.request.get(origin+'/?_task=mail')).text()).includes('id="mp-sign"'));
    assert.deepEqual(lee.logins,['_token,approval,inner,operation','_token,approval,inner,operation']);

    await switchDeviceAfterVerification();
    await add.click();
    await next.click();
    await label.fill('Replacement');
    await next.click();
    await page.getByRole('button',{name:'Verify new passkey'}).click();
    await page.getByText('Passkey added',{exact:true}).waitFor();
    await next.click();
    await page.locator('.mp-key-name',{hasText:'Replacement'}).waitFor();
    const activeCookies=await page.context().cookies();
    await page.locator('tr[data-key]',{hasText:'Backup key'}).locator('[data-op=delete]').click();
    assert.match(await guide.innerText(),/You’ll be signed out/);
    await next.click();
    assert.match(await guide.innerText(),/Use “Replacement”.*You’ll be signed out/);
    // Interrupt the immediate path before it can touch Redis. The redirect and
    // denial of the old session must not depend on the background worker.
    sql('REVOKE UPDATE(requested_at) ON mp_cleanup FROM mp_web');
    try {
        await page.getByRole('button',{name:'Verify and delete'}).click();
        await page.locator('#mp-sign').waitFor();
        assert.equal(sql('SELECT count(*) FROM mp_cleanup WHERE credential_ref IS NOT NULL'),'1');
    } finally {
        sql('GRANT UPDATE(requested_at) ON mp_cleanup TO mp_web');
    }
    const afterDeletion=await page.context().cookies();
    assert.ok(!afterDeletion.some(c=>c.name==='roundcube_sessauth'));
    assert.notEqual(afterDeletion.find(c=>c.name==='roundcube_sessid')?.value,
        activeCookies.find(c=>c.name==='roundcube_sessid').value);
    await old.addCookies(activeCookies);
    assert.ok((await (await old.request.get(origin+'/?_task=mail')).text()).includes('id="mp-sign"'));
    cleanup();
    assert.equal(sql('SELECT count(*) FROM mp_cleanup'),'0');
    console.log('PASS current key sign-out while immediate cleanup is unavailable');
    await page.click('#mp-sign');
    await page.waitForURL(/_task=mail/);
    console.log('PASS deleting current key warns twice, signs out, rejects old cookies and permits replacement login');
    await page.goto(origin+'/?_task=settings&_action=plugin.passkeys');
    const interrupted=await pendingRename(page,'Replacement','After reset');
    interrupted.abort();
    await page.locator('#mp-status.mp-error').waitFor();
    const before=await page.context().cookies();
    await page.context().clearCookies();
    await page.goto(origin);
    let held;
    await page.route('**/*_action=login',async route=>{
        held=route.request().postDataJSON();
        issue('lee');
        await route.continue();
    },{times:1});
    const denied=page.waitForResponse(r=>r.url().endsWith('action=login'));
    await page.click('#mp-sign');
    assert.equal((await denied).status(),403);
    await page.waitForURL(/_action=login/);
    await page.goto(origin);
    assert.equal(await tryPost(page,'login',{inner:held.inner,operation:held.operation,approval:held.approval}),403);
    await old.addCookies(before);
    const revoked=await old.request.post(origin+'/?_task=settings&_action=plugin.mp-manage',{
        form:interrupted.fields, headers:{Origin:origin}
    });
    assert.equal(revoked.status(),403);
    assert.equal(names(),'');
    console.log('PASS a reset blocks an already approved passkey change');
    for (const route of ['/?_task=mail','/?_task=settings',path,'/?_task=mail&_action=refresh']) {
        const response=await old.request.get(origin+route);
        assert.ok(response.status()===403 || (await response.text()).includes('id="mp-sign"'));
    }
    await sam.page.reload();
    assert.equal(await sam.page.evaluate(()=>rcmail.env.task),'mail');
    console.log('PASS deletion revokes old key sessions, reset interrupts login, blocks replay and spares Sam');
    for (const [marker,on,off] of [
        ['plugin disabled',()=>writeFileSync('local/disabled','1'),()=>unlinkSync('local/disabled')],
        ['alternate auth plugin',()=>writeFileSync('local/alternate','1'),()=>unlinkSync('local/alternate')],
        ['missing wrapping key',()=>renameSync('local/server','local/parked'),()=>renameSync('local/parked','local/server')]
    ]) {
        on();
        try {assert.ok(await status()>=400,marker)} finally {off()}
        assert.equal(await status(),200);
        console.log('PASS closed gateway for '+marker);
    }
    const draft=await sam.page.evaluate(async()=>{
        const compose=await fetch('./?_task=mail&_action=compose');
        const id=new URL(compose.url).searchParams.get('_id');
        const response=await fetch('./?_task=mail&_action=send',{method:'POST',body:new URLSearchParams({
            _token:rcmail.env.request_token,_id:id,_from:'sam@example.org',_to:'lee@example.org',
            _subject:'Saved before timeout',_message:'Unsent sample',_is_html:0,_draft:1,_framed:1
        })});
        return (await response.text()).includes('set_draft_id');
    });
    assert.ok(draft,'Saved draft UID');
    const sid=(await sam.page.context().cookies()).find(c=>c.name==='roundcube_sessid').value;
    execFileSync('docker',['compose','-f','integration.yaml','exec','-T','web','php','/opt/check-session.php'],{input:sid});
    console.log('PASS active session password absent in clear, absolute expiry despite activity');
    compose('cache','redis-cli','DEL','mp:idle:'+sid);
    const refresh=await sam.page.request.get(origin+'/?_task=mail&_action=refresh');
    assert.equal(refresh.status(),403);
    console.log('PASS background refresh denied on idle expiry');
    async function repeat() {
        await sam.page.context().clearCookies();
        await sam.page.goto(origin);
        await sam.page.click('#mp-sign');
        await sam.page.waitForURL(/_task=mail/);
    }
    await repeat();
    await sam.page.goto(origin+'/?_task=mail&_mbox=Drafts');
    await sam.page.getByText('Saved before timeout',{exact:false}).first().waitFor();
    console.log('PASS saved draft survives idle expiry and reauthentication');
    writeFileSync('local/ip-change','1');
    try {
        assert.equal((await sam.page.request.get(origin+'/?_task=mail')).status(),403);
    } finally {unlinkSync('local/ip-change')}
    console.log('PASS changed client IP rejected');
    await repeat();
    await sam.page.goto(origin+'/?_task=logout&_token='+encodeURIComponent(await sam.page.evaluate(()=>rcmail.env.request_token)));
    await sam.page.locator('#mp-sign').waitFor();
    console.log('PASS native logout returns to mandatory sign-in');
    const mail=['up','-d','--force-recreate','mail'];
    try {
        stack(mail,{SAM_TEST_PASSWORD:'rotated'});
        await sam.page.waitForTimeout(3500);
        const denied=sam.page.waitForResponse(r=>r.url().endsWith('action=login'));
        await sam.page.click('#mp-sign');
        assert.equal((await denied).status(),401);
        await sam.page.waitForURL(/_action=login/);
        await sam.page.locator('#mp-sign').waitFor();
        console.log('PASS stale backend password denied');
    } finally {stack(mail)}
    stack(['stop','cache']);
    try {
        assert.ok(await status()>=400);
        try {
            issue('sam');
            throw Error('Expected pending cleanup');
        } catch (error) {assert.equal(error.status,3)}
        assert.equal(compose('db','psql','-U','postgres','-d','roundcube','-Atc','select count(*) from mp_cleanup'),'1');
    } finally {stack(['start','cache'])}
    await sam.page.waitForTimeout(1200);
    cleanup();
    assert.equal(compose('db','psql','-U','postgres','-d','roundcube','-Atc','select count(*) from mp_cleanup'),'0');
    assert.equal(await status(),200);
    console.log('PASS Redis outage blocks access, reset commits and cleanup retries');
    const audit=sql('SELECT row_to_json(a) FROM mp_audit a');
    const trace=stack(['logs','web','gateway']).toString();
    assert.ok(trace.includes('passkeys {'));
    assert.ok(audit.includes('"outcome":"failure"'));
    assert.ok(['orchid','peach',previous,replacement,...sensitive,only,sid].every(value=>
        value && !audit.includes(value) && !trace.includes(value)));
    console.log('PASS failures and successes recorded without fixture passwords, codes, session, credential or intermediate');
} finally {await browser.close()}
