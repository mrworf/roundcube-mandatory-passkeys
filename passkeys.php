<?php
// SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

use MandatoryPasskeys\{Audit,Ceremonies,Envelope,OperationConflict,Sessions};

require_once __DIR__.'/vendor/autoload.php';

final class passkeys extends rcube_plugin
{
    private rcmail $app;
    private PDO $db;
    private Redis $cache;
    private Sessions $sessions;
    private Ceremonies $service;
    private array $policy;
    private ?array $candidate = null;

    public function init()
    {
        if (PHP_SAPI==='cli') {
            return;
        }
        try {
            $this->app = rcmail::get_instance();
            $p = $this->policy = require getenv('PASSKEYS_CONFIG');
            $config = $this->app->config;
            Envelope::require(MandatoryPasskeys\Compatibility::supports(RCMAIL_VERSION) && rcube_utils::https_check()
                && 'https://'.$_SERVER['HTTP_HOST']===$p['origin']
                && $config->get('imap_host')===$p['imap_host']
                && $config->get('smtp_host')===$p['smtp_host']
                && $config->get('plugins')[0]==='passkeys'
                && !array_diff($config->get('plugins'),['passkeys','archive','zipdownload','contextmenu','banner_ics',
                    'newmail_notifier','html5_notifier','show_folder_size'])
                && !array_diff($config->get('plugins'),$this->app->plugins->loaded_plugins())
                && $config->get('login_lc',2)===($p['login_lc'] ?? 2)
                && $config->get('username_domain','')===($p['username_domain'] ?? '')
                && (bool)$config->get('username_domain_forced')===(bool)($p['username_domain_forced'] ?? false)
                && !$config->get('oauth_provider') && !$config->get('user_aliases')
                && $config->get('session_storage')==='redis' && $config->get('ip_check')
                && strlen($config->get('des_key'))===32 && $config->get('cipher_method')==='AES-256-GCM'
                && !hash_equals($config->get('des_key'),hex2bin(trim(file_get_contents($p['key'])))));
            $this->db = new PDO($p['dsn'],$p['user'],$p['password']);
            $this->cache = $this->app->get_redis();
            $this->sessions = new Sessions($this->cache);
            $this->service = new Ceremonies($this->db,$this->cache,$p,rcube_utils::remote_addr());
        } catch (Throwable) {
            Audit::failure(null,'service','initialization_failed');
            $this->stop(503);
        }
        $this->add_texts('localization');
        foreach (['startup','authenticate','login_after','logout_after','login_failed','loginform_content','settings_actions','session_destroy'] as $name) {
            $this->add_hook($name,[$this,$name]);
        }
        $this->register_action('plugin.passkeys',[$this,'settings']);
    }

    public function ready(): bool
    {
        $this->db->query('SELECT k.pending_until,v.ciphertext,e.phase,a.handle,j.credential_ref,l.id FROM mp_account a, mp_credential k,
            mp_vault v,mp_enrollment e,mp_cleanup j,mp_audit l LIMIT 0');
        return (bool)$this->cache->ping() && $this->authenticate(['valid'=>true])['abort'];
    }

    private function stop(int $status): never
    {
        http_response_code($status);
        header('Cache-Control: no-store');
        exit('Webmail access unavailable');
    }

    private function failure(string $event = 'login', string $reason = 'rejected'): void
    {
        $ref = $this->candidate[0] ?? ($this->service->auditContext() + ($_SESSION['mp'] ?? []));
        Audit::failure($this->db,$event,$reason,$ref,rcube_utils::remote_addr(),$ref['operation'] ?? null);
    }

    private function watch(array $ref): void
    {
        $sid = session_id();
        register_shutdown_function(function () use ($ref,$sid) {
            try {
                if ($this->service->valid($ref) && $this->sessions->indexed($ref,$sid)) {
                    return;
                }
            } catch (Throwable) {
                // Erase a late session write if revocation cannot be ruled out.
            }
            $this->cache->del($sid);
        });
    }

    public function startup($args)
    {
        $signed = !empty($_SESSION['user_id']);
        $ref = $_SESSION['mp'] ?? null;
        if ($signed) {
            try {
                Envelope::require($ref && $_SESSION['username']===$ref['mailbox']
                    && $_SESSION['storage_host']===rcube_utils::parse_host_uri($this->policy['imap_host'],143,993)[0]
                    && $this->service->valid($ref) && $this->app->session->check_auth()
                    && $args['task']!=='login');
                $this->sessions->check($ref);
                $this->watch($ref);
                if ($this->app->output->type==='html') {
                    $this->include_script('client.js');
                }
            } catch (Throwable) {
                $this->failure('session','access_denied');
                $this->app->kill_session();
                $this->stop(403);
            }
        } elseif ($ref) {
            $this->stop(403);
        }

        $login = $args['task']==='login' && $args['action']==='login';
        if (!$login && !str_starts_with($args['action'],'plugin.mp-')) {
            return $args;
        }
        $step = substr($args['action'],10);
        $event = $login ? 'login' : match ($step) {
            'begin','register' => 'enrollment',
            'challenge','assert','manage','activity' => $step,
            default => 'request',
        };
        try {
            Envelope::require($_SERVER['REQUEST_METHOD']==='POST' && $_POST && $this->app->check_request()
                && ($_SERVER['HTTP_ORIGIN'] ?? '')===$this->policy['origin'] && ($signed || !empty($_SESSION['temp'])));
            if ($login && (!isset($_POST['inner']) || !is_string($_POST['inner']))) {
                $this->failure();
                $this->stop(403);
            }
            if ($step==='activity' && $signed) {
                $this->sessions->check($ref,true);
                http_response_code(204);
                exit;
            }
            $rate = 'mp:limit:'.rcube_utils::remote_addr().':'.intdiv(time(),60);
            $count = $this->cache->incr($rate);
            Envelope::require($count && $count<=120 && $this->cache->expire($rate,90));
            if ($login) {
                Envelope::require(!$signed && isset($_POST['inner']) && !isset($_POST['_user'])
                    && !isset($_POST['_pass']) && !isset($_POST['_host']));
                $this->candidate = $this->service->authorize($_POST);
                return $args;
            }
            $payload = $this->service->dispatch($step,$_POST,$ref);
            if ($step === 'manage' && !empty($payload['signedOut'])) {
                // Do not reuse this session ID for the sign-in page. A delayed
                // purge may still remove it. This must work even if Redis is down.
                $authCookie = $this->app->config->get('session_auth_name') ?: 'roundcube_sessauth';
                rcube_utils::setcookie(session_name(), '', time()-60);
                rcube_utils::setcookie($authCookie, '', time()-60);
                session_abort();
            }
            header('Cache-Control: no-store');
            header('Content-Type: application/json');
            echo json_encode($payload,JSON_THROW_ON_ERROR);
            exit;
        } catch (OperationConflict) {
            $this->failure($event,'operation_conflict');
            $this->stop($signed ? 409 : 403);
        } catch (Throwable $error) {
            $this->failure($event, $error instanceof PDOException || $error instanceof RedisException
                ? 'dependency_failed' : 'rejected');
            if ($this->policy['greenmail'] ?? false) {
                error_log(get_class($error).' '.basename($error->getFile()).' '.$error->getLine().' caller '.($error->getTrace()[0]['line'] ?? 0));
            }
            $this->stop(403);
        }
    }

    public function authenticate($args)
    {
        if (!isset($this->candidate[2]) || !$args['valid'] || !empty($args['abort'])) {
            return ['valid'=>false,'abort'=>true,'break'=>true];
        }
        [, $user,$pass] = $this->candidate;
        unset($this->candidate[2]);
        return ['user'=>$user,'pass'=>$pass,'host'=>$this->policy['imap_host'],'cookiecheck'=>true,'break'=>true];
    }

    public function login_failed($args)
    {
        $this->failure('login','backend_rejected');
        $this->candidate = null;
        return $args;
    }

    public function login_after($args)
    {
        try {
            Envelope::require(isset($this->candidate[0]) && $_SESSION['storage_host']===
                rcube_utils::parse_host_uri($this->policy['imap_host'],143,993)[0]);
            $_SESSION['mp'] = $this->service->approve($this->candidate[0],$_SESSION['username']);
            $this->watch($_SESSION['mp']);
            return $args;
        } catch (Throwable) {
            $this->failure('login','approval_failed');
            $this->app->kill_session();
            $this->stop(403);
        }
    }

    public function logout_after($args)
    {
        // Do not reuse the old ID for a temporary login page. Parallel mail
        // requests may still close the old session after logout.
        $this->app->session->regenerate_id(true);
        header('Location: ./',true,303);
        exit;
    }

    public function session_destroy($args)
    {
        if (isset($_SESSION['mp'])) {
            $ref = $_SESSION['mp'];
            $this->sessions->end($ref);
            // Never let a failed audit write interrupt sign-out.
            try {
                Audit::atomic($this->db, fn(Audit $audit) => $audit->record(
                    'session_ended',$ref,Audit::operation(),ip:rcube_utils::remote_addr(),
                    target:Audit::keyRef($ref['credential_id'])));
            } catch (Throwable) {
                Audit::failure(null,'session_ended','audit_failed');
            }
        }
        return $args;
    }

    private function help(): string
    {
        return MandatoryPasskeys\Help::panel($this->policy, $this->gettext('help'),
            $this->gettext('contact'), $this->gettext('support'));
    }

    public function loginform_content($args)
    {
        $this->include_script('client.js');
        $this->include_stylesheet('style.css');
        $content = <<<'HTML'
        <section class="mp">
          <button type="button" id="mp-sign" class="btn btn-primary btn-block">Sign in with a passkey</button>
          <button type="button" id="mp-fields" class="btn btn-secondary btn-block">Enroll using an invitation</button>
          <div id="mp-progress" hidden>
            <ol class="mp-steps" aria-label="Enrollment progress" id="mp-step">
              <li>Mailbox</li><li>Create</li><li>Sign in</li>
            </ol>
            <h2 id="mp-heading" tabindex="-1" aria-describedby="mp-instructions"></h2>
            <p id="mp-instructions"></p>
            <div id="mp-identity">
              <label>Mailbox<input data-1p-ignore autocomplete="off" class="form-control" id="mp-mailbox"></label>
              <label>Passkey name<input data-1p-ignore autocomplete="off" class="form-control" id="mp-name" maxlength="128" placeholder="For example, Personal laptop"></label>
              <button type="button" class="btn btn-primary btn-block" id="mp-next">Continue</button>
            </div>
            <div id="mp-secrets" hidden>
              <label>Invitation code<input data-1p-ignore autocomplete="off" class="form-control" id="mp-invitation" type="password"></label>
              <label>Mailbox password<input data-1p-ignore autocomplete="off" class="form-control" id="mp-password" type="password"></label>
              <button type="button" class="btn btn-primary btn-block" id="mp-enroll">Create passkey</button>
            </div>
            <div class="mp-navigation">
              <button type="button" class="btn btn-secondary" id="mp-back">Back</button>
              <button type="button" class="btn btn-secondary" id="mp-cancel">Cancel</button>
            </div>
            <button type="button" id="mp-continue" hidden class="btn btn-primary btn-block" aria-describedby="mp-instructions">Continue to sign in</button>
          </div>
          <div role="status" aria-live="polite" id="mp-status"></div>
          <noscript>JavaScript and a PRF-capable passkey are required.</noscript>
        HTML;
        $args['inputs'] = [];
        $args['buttons'] = [['outterclass'=>'mp-wrapper','content'=>$content.$this->help().'</section>']];
        return $args;
    }

    public function settings_actions($args)
    {
        $args['actions'][] = ['action'=>'plugin.passkeys','class'=>'passkeys','label'=>'keys','title'=>'keys','domain'=>'passkeys'];
        return $args;
    }

    public function settings()
    {
        $this->include_stylesheet('style.css');
        $this->register_handler('plugin.body',[$this,'table']);
        $this->app->output->set_pagetitle('Passkeys');
        $this->app->output->send('plugin');
    }

    public function table(): string
    {
        $ref = $_SESSION['mp'];
        $rows = $this->service->listing($ref);
        $html = '<section class="mp mp-list"><div id="mp-overview"><h2>Your passkeys</h2><table class="table"><thead><tr>
            <th>Name</th><th>Created</th><th>Last used</th><th>IP address</th><th>Actions</th></tr></thead><tbody>';
        foreach ($rows as $key) {
            $id = htmlspecialchars($key['credential_id']);
            $html .= '<tr data-key="'.$id.'"><td><span class="mp-key-name">'.htmlspecialchars($key['name']).'</span>'.
                ($ref['credential_id']===$id ? ' <small>Current session</small>' : '').'</td>';
            foreach (['created_at','last_used_at'] as $field) {
                $html .= '<td>'.($key[$field] ? '<time datetime="'.date(DATE_ATOM,strtotime($key[$field])).'"></time>' : 'Never').'</td>';
            }
            $html .= '<td>'.htmlspecialchars($key['last_used_ip'] ?? '—').'</td><td>
                <button type="button" class="btn btn-secondary btn-sm" data-op="rename">Rename</button> <button type="button" class="btn btn-danger btn-sm" data-op="delete">Delete</button></td></tr>';
        }
        $html .= <<<'HTML'
        </tbody></table>
        <button type="button" class="btn btn-primary" data-op="add">Add passkey</button>
        </div>
        <section id="mp-flow" aria-labelledby="mp-flow-title" hidden>
          <h2 id="mp-flow-title"></h2>
          <ol class="mp-steps" aria-label="Progress"></ol>
          <h3 id="mp-flow-heading" tabindex="-1" aria-describedby="mp-flow-guide"></h3>
          <p id="mp-flow-guide"></p>
          <div id="mp-flow-label" hidden>
            <label for="mp-flow-name">Passkey name</label>
            <input class="form-control" id="mp-flow-name" data-1p-ignore autocomplete="off"
                   maxlength="128" placeholder="For example, Backup security key" required>
          </div>
          <div class="mp-actions">
            <button type="button" id="mp-flow-next" class="btn btn-primary"></button>
            <button type="button" id="mp-flow-cancel" class="btn btn-secondary">Cancel</button>
          </div>
        </section>
        <div role="status" aria-live="polite" id="mp-status"></div>
        HTML;
        return $html.$this->help().'</section>';
    }
}
