<?php

// Runs without Roundcube: php tests/run.php
// The few Roundcube classes the plugin uses are stood in for below, and its one HTTP function is
// replaced by a list of prepared answers.

error_reporting(E_ALL);
set_error_handler(function ($no, $text, $file, $line) {
    throw new ErrorException($text, 0, $no, $file, $line);
});

class rcube_plugin
{
    public function load_config() {}
    public function register_action($action, $callback) {}
    public function add_hook($name, $callback) { rcmail::$me->hooks[$name] = $callback; }
    public function add_texts($folder) {}
    public function gettext($name) { return "[{$name}]"; }
}

class rcube
{
    public static function Q($text) { return htmlspecialchars($text, ENT_QUOTES); }
}

class rcube_utils
{
    const INPUT_POST = 2;
    const INPUT_GPC = 3;

    public static function temp_filename($name, $unique, $create)
    {
        return sys_get_temp_dir() . '/RCMTEMP' . $name;
    }

    public static function get_input_string($name, $source, $allow_html = false)
    {
        return $_POST[$name] ?? '';
    }

    public static function idn_to_utf8($text)
    {
        return strpos($text, 'xn--bad') ? '' : str_replace('xn--mller-kva.de', 'müller.de', $text);
    }
}

class rcube_mime
{
    // stands in for Roundcube's parser: "Name <a@b>, c@d"
    public static function decode_address_list($input, $max = null, $decode = true)
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $input))) as $entry) {
            $mail = preg_match('/<(.*)>/', $entry, $m) ? $m[1] : (strpos($entry, '@') ? $entry : '');
            $out[] = ['name' => $mail ? '' : $entry, 'mailto' => $mail];
        }
        return $out;
    }
}

class rcube_message
{
    public static $parts = [];
    public $attachments;

    public function __construct($uid, $folder)
    {
        $this->attachments = self::$parts;
    }

    public function get_part_body($id, $formatted, $max, $file)
    {
        fwrite($file, 'attachment bytes');
        rewind($file);
        return true;
    }
}

class rcmail_action_mail_index
{
    public static function attachment_name($part)
    {
        return $part->filename;
    }
}

// Stands in for the stored session. $stored is what other requests see.
class session_stub
{
    public $nowrite = false;
    public $sent = false; // the page is out: as in PHP, a closed session cannot be started again
    private $active = true;
    public $stored = [];

    public function reload()
    {
        $_SESSION = $this->stored + $_SESSION;
    }

    public function remove($key)
    {
        unset($_SESSION[$key]);
    }

    public function write_close()
    {
        if ($this->active && !$this->nowrite) {
            $this->stored = $_SESSION;
        }
        $this->active = false;
    }

    public function start()
    {
        if ($this->sent) {
            return;
        }
        $this->active = true;
        $_SESSION = $this->stored;
    }
}

class rcmail
{
    public static $me;
    public $session;
    public $action = '';
    public $config;
    public $output;
    public $settings = [];
    public $answer;
    public $token_ok = true;
    public $hooks = [];
    public $at_end = [];

    public static function get_instance()
    {
        return self::$me;
    }

    public function __construct()
    {
        $this->config = $this->output = $this;
        $this->session = new session_stub();
    }

    public function get($name)
    {
        return $this->settings[$name] ?? null;
    }

    public function encrypt($text)
    {
        return 'enc:' . strrev(base64_encode($text));
    }

    public function decrypt($text)
    {
        return strpos($text, 'enc:') === 0 ? base64_decode(strrev(substr($text, 4))) : false;
    }

    public function request_security_check($mode)
    {
        if (!$this->token_ok) {
            throw new LogicException('request token refused');
        }
    }

    public function command($name, $answer)
    {
        $this->answer = $answer;
    }

    public function send() {}

    public function add_shutdown_function($function)
    {
        $this->at_end[] = $function;
    }
}

require __DIR__ . '/../abrdrive.php';

class abrdrive_test extends abrdrive
{
    public $answers = [];
    public $calls = [];
    public $file;
    public $locked = [];
    public $meanwhile; // what another request does while the first call waits

    protected function http($method, $url, array $options)
    {
        if ($this->meanwhile) {
            ($this->meanwhile)();
            $this->meanwhile = null;
        }
        $lock = fopen(rcube_utils::temp_filename('abrdrive' . sha1(session_id()), false, false), 'w');
        $this->locked[] = !flock($lock, LOCK_EX | LOCK_NB);
        if (isset($options['multipart'])) {
            $file = $options['multipart'][1]['contents'];
            $this->file = [stream_get_meta_data($file)['uri'], stream_get_contents($file)];
        }
        $this->calls[] = [$method, $url, $options];
        if (!$this->answers) {
            throw new LogicException("unexpected call: {$method} {$url}");
        }
        return array_shift($this->answers);
    }

    // One browser call. $answers are the server's, in order.
    public function run($action, array $post = [], array $answers = [])
    {
        [$_POST, $this->answers, $this->calls, $this->locked] = [$post + ['_remote' => '1'], $answers, [], []];
        rcmail::$me->action = "plugin.abrdrive.{$action}";
        $this->action();
        same(true, rcmail::$me->session->nowrite);
        $_SESSION = rcmail::$me->session->stored; // the next request starts from what was written
        same([], $this->answers, 'every prepared answer was asked for');
        return rcmail::$me->answer;
    }

    // Roundcube sends the mail of compose window c1; gives the hook's answer.
    public function mail($to, $cc = '', $bcc = '', array $answers = [], array $post = [], $end = 'message_sent', $abort = false)
    {
        [$_POST, $this->answers, $this->calls] = [$post + ['_id' => 'c1', '_message' => '<a href="' . htmlspecialchars(LINK) . '">'], $answers, []];
        rcmail::$me->session->nowrite = false;
        rcmail::$me->action = 'send';
        $this->init();
        $compose = &$_SESSION['compose_data_c1']; // as Roundcube's send action holds it
        $compose['changed'] = true;
        $args = ['message' => new mail_stub(['Cc' => $cc, 'Bcc' => $bcc]), 'mailto' => $to, 'abort' => $abort];
        $answer = call_user_func(rcmail::$me->hooks['message_before_send'], $args) + $args;
        $compose['later'] = true;
        same([true, true, false], [$_SESSION['compose_data_c1']['changed'], $_SESSION['compose_data_c1']['later'], rcmail::$me->session->nowrite], "Roundcube's own data");
        if (!$answer['abort'] && $end) {
            $answer = call_user_func(rcmail::$me->hooks[$end], ['error' => 'smtp'] + $answer);
        }
        rcmail::$me->session->sent = true;
        while ($function = array_shift(rcmail::$me->at_end)) {
            $function();
        }
        same([], $this->answers, 'every prepared answer was asked for');
        rcmail::$me->session->write_close();
        rcmail::$me->session->sent = false;
        rcmail::$me->session->start();
        foreach (['lists' => [], 'lock' => null, 'ending' => false] as $name => $value) { // the request is over: PHP lets go of the lock
            $property = new ReflectionProperty(abrdrive::class, $name);
            PHP_VERSION_ID < 80100 && $property->setAccessible(true);
            $property->setValue($this, $value);
        }
        return $answer;
    }
}

class mail_stub
{
    private $headers;

    public function __construct($headers)
    {
        $this->headers = $headers;
    }

    public function headers()
    {
        return array_filter($this->headers);
    }
}

function same($expected, $actual, $what = '')
{
    if ($expected !== $actual) {
        throw new Exception(trim("{$what}: expected ") . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function plugin(array $settings = [])
{
    $_SESSION = ['language' => 'fa_IR', 'compose_data_c1' => ['id' => 'c1']];
    rcmail::$me = new rcmail();
    rcmail::$me->settings = $settings + [
        'abrdrive_identity_url' => 'https://id.example.com/',
        'abrdrive_nodebalancer_url' => 'https://nb.example.com',
    ];
    rcmail::$me->session->stored = $_SESSION;
    $plugin = new abrdrive_test();
    $plugin->init();
    return $plugin;
}

// The sign-in as stored in the session, after merging $change into it.
function state(array $change = [])
{
    $state = json_decode((string) rcmail::$me->decrypt($_SESSION['abrdrive'] ?? ''), true) ?: [];
    if ($change) {
        $state = $change + $state;
        $_SESSION['abrdrive'] = rcmail::$me->encrypt(json_encode($state));
        rcmail::$me->session->stored = $_SESSION;
    }
    return $state;
}

function signed_in(array $settings = [])
{
    $plugin = plugin($settings);
    state(['access' => 'ACCESS', 'refresh' => 'REFRESH', 'expires' => time() + 600, 'email' => 'me@example.com',
        'node' => 'https://node.example.com', 'container' => 'me_box']);
    return $plugin;
}

function tokens($access)
{
    // the characters make the base64url of the claims hold - and _; $access is the token's signature part
    $claims = rtrim(strtr(base64_encode(json_encode(['email' => 'me@example.com', 'name' => '~~~???>>>'])), '+/', '-_'), '=');
    return [200, ['access_token' => "h.{$claims}.{$access}", 'refresh_token' => 'R-' . $access, 'expires_in' => 3600]];
}

const DEVICE = [200, ['device_code' => 'DEV', 'user_code' => '1234-5678', 'expires_in' => 600,
    'verification_uri' => 'https://id.example.com/connect/verify',
    'verification_uri_complete' => 'https://id.example.com/connect/verify?user_code=1234-5678']];

const SHARE = ['_id' => 'f1', '_compose' => 'c1', '_folder' => '0', '_audience' => 'people', '_expires' => '2999-01-01T00:00:00.000Z'];

// as Sharing builds it: stamp, node, file id (f1) and name
const LINK = 'https://app.example.com/download/members/20261225101112/aHR0cHM/ZjE/bmFtZQ?x=1&y=2';
const MADE = [201, ['link' => LINK, 'stamp' => 20261225101112]];
const OK = [202, null];

// What the last calls changed on shares: S1-Add-a@example.com,b@example.com
function changes($p)
{
    $out = [];
    foreach ($p->calls as [$method, $url, $options]) {
        if ($method === 'PUT') {
            $out[] = preg_replace('~.*/Shares/(\w+)/Recipients/(\w+)$~', '$1-$2-', $url) . implode(',', $options['json']);
        }
    }
    return $out;
}

// The caller's own shares as the server lists them, with the one MADE makes for $recipients last.
function listed(array $recipients = ['me@example.com'])
{
    return [200, ['items' => [
        ['id' => 'S0', 'fileId' => 'f1', 'stamp' => 20261225101113, 'recipients' => ['x@example.com']],
        ['id' => 'S9', 'fileId' => 'f9', 'stamp' => 20261225101112, 'recipients' => ['x@example.com']],
        ['id' => 'S1', 'fileId' => 'f1', 'stamp' => 20261225101112, 'recipients' => $recipients],
    ]]];
}

const SAVE = ['_uid' => '7', '_mbox' => 'INBOX', '_part' => '2', '_box' => 'Mail/2026'];

function attachment(array $change = [])
{
    rcube_message::$parts = [(object) ($change + ['mime_id' => '2', 'filename' => 'گزارش "x".pdf', 'mimetype' => 'application/pdf'])];
}

$tests = [
    'sign-in asks for a code and shows only the code and the page' => function () {
        $p = plugin();
        same(['code' => '1234-5678', 'url' => 'https://id.example.com/connect/verify?user_code=1234-5678', 'wait' => 5], $p->run('signin', [], [DEVICE]));
        same(['POST', 'https://id.example.com/connect/device', ['form_params' => [
            'client_id' => 'abrdrive-device', 'scope' => 'email profile api offline_access']]], $p->calls[0]);
        same('DEV', state()['device']);
    },
    'a sign-in page that is not a web address is refused' => function () {
        $bad = DEVICE;
        $bad[1]['verification_uri_complete'] = 'javascript:alert(1)//https://x';
        same(['error' => 'errSignIn'], plugin()->run('signin', [], [$bad]));
        same(['error' => 'errSignIn'], plugin()->run('signin', [], [[400, ['error' => 'invalid_client']]]));
    },
    'polling: too early asks nothing, pending waits, slow_down waits longer' => function () {
        $p = plugin();
        $p->run('signin', [], [DEVICE]);
        same(true, $p->run('poll')['wait'] > 0);
        state(['next' => 0]);
        same(['wait' => 5], $p->run('poll', [], [[400, ['error' => 'authorization_pending']]]));
        same(['grant_type' => 'urn:ietf:params:oauth:grant-type:device_code', 'client_id' => 'abrdrive-device', 'device_code' => 'DEV'],
            $p->calls[0][2]['form_params']);
        state(['next' => 0]);
        same(['wait' => 10], $p->run('poll', [], [[400, ['error' => 'slow_down']]]));
        state(['next' => 0]);
        same(['wait' => 15], $p->run('poll', [], [[0, null]]), 'no answer');
    },
    'polling: approved keeps the tokens encrypted and tells the browser nothing' => function () {
        $p = plugin();
        $p->run('signin', [], [DEVICE]);
        state(['next' => 0]);
        same(['done' => true], $p->run('poll', [], [tokens('T1')]));
        same([tokens('T1')[1]['access_token'], 'R-T1', 'me@example.com', false], [state()['access'], state()['refresh'], state()['email'], isset(state()['device'])]);
        same(false, strpos(json_encode($_SESSION), 'T1'));
        same(['done' => true], $p->run('poll'), 'a second poll keeps the sign-in');
        same('R-T1', state()['refresh']);
    },
    'polling: denied, expired and unknown refusals end the sign-in' => function () {
        foreach (['access_denied' => 'errConsent', 'expired_token' => 'errCodeExpired', 'invalid_grant' => 'errSignIn'] as $error => $key) {
            $p = plugin();
            $p->run('signin', [], [DEVICE]);
            state(['next' => 0]);
            same(['error' => $key], $p->run('poll', [], [[400, ['error' => $error]]]));
            same([], state());
        }
        $p = plugin();
        $p->run('signin', [], [DEVICE]);
        state(['until' => time()]);
        same(['error' => 'errCodeExpired'], $p->run('poll'), 'past its life, without a call');
    },
    'a token about to run out is refreshed first, and the new one is used' => function () {
        $p = signed_in();
        state(['expires' => time()]);
        $p->run('browse', ['_box' => 'Mail'], [tokens('T2'), [200, []]]);
        same(['grant_type' => 'refresh_token', 'client_id' => 'abrdrive-device', 'refresh_token' => 'REFRESH'], $p->calls[0][2]['form_params']);
        same('Bearer ' . tokens('T2')[1]['access_token'], $p->calls[1][2]['headers']['Authorization']);
        same(['R-T2', 'me@example.com', 'https://node.example.com'], [state()['refresh'], state()['email'], state()['node']], 'written at once');
        same([true, false], $p->locked, 'the lock is held for the renewal only');
    },
    'one renewal at a time: a request that waited uses the new token' => function () {
        $p = signed_in();
        state(['access' => 'NEW', 'refresh' => 'R-NEW']); // what another request wrote meanwhile
        $_SESSION['abrdrive'] = rcmail::$me->encrypt(json_encode(['access' => 'OLD', 'refresh' => 'R-OLD', 'expires' => 0] + state()));
        $p->run('browse', ['_box' => 'Mail'], [[200, []]]);
        same(['Bearer NEW', 1], [$p->calls[0][2]['headers']['Authorization'], count($p->calls)]);
        same('R-NEW', state()['refresh']);

        $_SESSION['abrdrive'] = rcmail::$me->encrypt(json_encode(['expires' => 0] + state()));
        rcmail::$me->session->stored['abrdrive'] = ''; // or signed out
        same(['error' => 'signedOut'], $p->run('browse', ['_box' => 'Mail']));
        same([], state());
    },
    'what other requests store during a renewal stays, and a logout stays a logout' => function () {
        $p = signed_in();
        state(['expires' => 0]);
        $p->meanwhile = function () {
            rcmail::$me->session->stored['compose_data_c1']['attachments'] = ['a1'];
        };
        $p->run('browse', ['_box' => 'Mail'], [tokens('T2'), [200, []]]);
        same([['a1'], 'R-T2'], [$_SESSION['compose_data_c1']['attachments'], state()['refresh']]);

        state(['expires' => 0]);
        $p->meanwhile = function () {
            rcmail::$me->session->stored = [];
        };
        same(['error' => 'signedOut'], $p->run('browse', ['_box' => 'Mail'], [tokens('T3')]));
        same([], rcmail::$me->session->stored);
    },
    'with PHP sessions, which Roundcube cannot reload, the sign-in is kept' => function () {
        $p = signed_in(['session_storage' => 'php']);
        rcmail::$me->session->stored = [];
        state(['expires' => 0]);
        $p->run('browse', ['_box' => 'Mail'], [tokens('T2'), [200, []]]);
        same('R-T2', state()['refresh']);
    },
    'a refused refresh signs out; an Identity that is away does not' => function () {
        $p = signed_in();
        state(['expires' => 0]);
        same(['error' => 'errGeneric'], $p->run('browse', ['_box' => 'Mail'], [[503, null]]));
        same('REFRESH', state()['refresh']);
        same(['error' => 'errSignIn'], $p->run('browse', ['_box' => 'Mail'], [[400, ['error' => 'invalid_grant']]]));
        same([], state());
        same(['error' => 'signedOut'], $p->run('browse', ['_box' => 'Mail']));
    },
    'a 401 from the node, and sign-out, forget the tokens' => function () {
        $p = signed_in();
        same(['error' => 'errSignIn'], $p->run('browse', ['_box' => 'Mail'], [[401, null]]));
        same([], state());
        $p = signed_in();
        $p->meanwhile = function () {
            rcmail::$me->session->stored['abrdrive'] = rcmail::$me->encrypt(json_encode(['access' => 'NEW'] + state()));
        };
        same(['error' => 'errSignIn'], $p->run('browse', ['_box' => 'Mail'], [[401, null]]));
        same('NEW', state()['access'], 'a late 401 for the old token');
        $p = signed_in();
        $p->run('signout');
        same('', $_SESSION['abrdrive']);
    },
    'the first browse finds the node and the account, then lists' => function () {
        $p = signed_in();
        state(['node' => '', 'container' => '']);
        $answer = $p->run('browse', [], [
            [200, ['url' => 'https://node2.example.com/']],
            [200, ['container' => 'c2', 'showingDisclaimer' => false]],
            [200, [['id' => 'd', 'name' => 'Mail', 'location' => '', 'type' => 'BOX'], ['id' => 'e', 'name' => 'a.txt', 'location' => 'X', 'type' => 'FILE']]],
        ]);
        same('https://nb.example.com/Selection/Assign/me%40example.com', $p->calls[0][1]);
        same('https://node2.example.com/api/v1/boxes/sub-boxes-files/skip/0/take/100', $p->calls[2][1]);
        same(['x-container' => 'c2', 'Authorization' => 'Bearer ACCESS'], $p->calls[2][2]['headers']);
        same(['rows' => [['id' => 'd', 'name' => 'Mail', 'path' => 'Mail', 'folder' => true], ['id' => 'e', 'name' => 'a.txt', 'path' => 'X/a.txt', 'folder' => false]],
            'more' => false, 'email' => 'me@example.com', 'terms' => false], $answer);
    },
    'a node that is no web address, or drops from https to http, is refused' => function () {
        foreach (['http://node.example.com', 'file:///etc/passwd', 'https://u:p@node.example.com', null] as $url) {
            $p = signed_in(['abrdrive_nodebalancer_url' => 'HTTPS://nb.example.com']);
            state(['node' => '']);
            same(['error' => 'errNoNode'], $p->run('browse', [], [[200, ['url' => $url]]]), (string) $url);
        }
    },
    'an http node balancer beside an https Identity is refused before any call' => function () {
        $p = signed_in(['abrdrive_nodebalancer_url' => 'http://nb.example.com']);
        state(['node' => '']);
        same(['error' => 'errNotConfigured'], $p->run('browse'));
        same([], $p->calls);
    },
    'server addresses: only plain http(s) addresses from the configuration' => function () {
        foreach (['', null, 'id.example.com', 'ftp://id.example.com', 'file:///x', 'https://', 'https://a:b@id.example.com',
            'https://id.example.com/?x=1', 'https://id.example.com/#x', "https://id.example.com/\nx", ['https://id.example.com']] as $url) {
            same(['error' => 'errNotConfigured'], plugin(['abrdrive_identity_url' => $url])->run('signin'), json_encode($url));
        }
        foreach (['http://localhost:5001/', 'https://id.example.com/base/'] as $url) {
            $p = plugin(['abrdrive_identity_url' => $url]);
            $p->run('signin', [], [DEVICE]);
            same(rtrim($url, '/') . '/connect/device', $p->calls[0][1]);
        }
        $p = signed_in();
        $p->run('browse', ['_box' => 'x', '_url' => 'https://other.example', 'abrdrive_identity_url' => 'https://other.example'], [[200, []]]);
        same(0, strpos($p->calls[0][1], 'https://node.example.com/'), 'nothing from the browser changes the address');
    },
    'a share for the people on the mail starts with the user alone' => function () {
        $p = signed_in();
        $answer = $p->run('share', ['_to' => 'a@example.com', '_password' => 'گذر<b>'] + SHARE,
            [[200, ['link' => 'https://app.example.com/shared/k?culture=fa', 'stamp' => 1]]]);
        same(['link' => 'https://app.example.com/shared/k?culture=fa'], $answer);
        same('https://node.example.com/api/v1/IOService/Proxy/Shares', $p->calls[0][1]);
        same(['id' => 'f1', 'forMembersOnly' => true, 'accessMode' => 'downloadOnly', 'expiresOn' => '2999-01-01T00:00:00.000Z', 'language' => 'fa',
            'recipients' => ['me@example.com'], 'password' => base64_encode('گذر<b>')], $p->calls[0][2]['json']);
    },
    'sending: a share for people is opened to the final To, Cc and Bcc' => function () {
        $p = signed_in();
        $p->run('share', SHARE, [MADE]);
        same(false, $p->mail('undisclosed-recipients:;', 'A <a@example.com>', 'a@example.com, C@example.com', [listed(), OK, OK])['abort']);
        same('https://node.example.com/api/v1/IOService/Proxy/Shares/Files/Skip/0/Take/100/Type/10/IsActive/true/Stat', $p->calls[0][1]);
        same(['S1-Remove-me@example.com', 'S1-Add-a@example.com,c@example.com'], changes($p));
        same(0, count(preg_grep('/^abrdrive_share/', array_keys(rcmail::$me->session->stored))), 'forgotten once sent');

        $p->run('share', SHARE, [MADE]);
        same(false, $p->mail('ME@example.com, a@example.com', '', '', [listed(), OK])['abort']);
        same(['S1-Add-a@example.com'], changes($p), 'the user is on the mail too');
    },
    'sending: a share that cannot be opened stops the mail and is closed again' => function () {
        $p = signed_in();
        $p->run('share', SHARE, [MADE]);
        $refused = [400, ['code' => 'RECIPIENT_INVALID', 'entry' => 'b&c@example.com']];
        $answer = $p->mail('b&c@example.com', '', '', [listed(), OK, $refused, listed([])]);
        same([true, false, '[errNotSent] [errRecipient] b&amp;c@example.com'], [$answer['abort'], $answer['result'], $answer['error']]);
        same(false, $p->mail('a@example.com', '', '', [listed([]), OK])['abort'], 'the next try asks the server again');
        same(['S1-Add-a@example.com'], changes($p));

        // the answer to Add got lost: it may have worked
        $p->run('share', SHARE, [MADE]);
        same('[errNotSent] [errGeneric] ', $p->mail('a@example.com', '', '', [listed(), OK, [0, null], listed(['a@example.com']), OK])['error'] . ' ');
        same('S1-Remove-a@example.com', changes($p)[2]);
        same('[errNotSent] [errGeneric]  [errStillOpen]', $p->mail('a@example.com', '', '', [listed([]), [0, null], [0, null], [0, null]])['error']);
        // Add ends after the list was read: the second look, at the end of the request, finds them
        same('[errNotSent] [errGeneric]  [errStillOpen]', $p->mail('a@example.com', '', '', [listed([]), [0, null], listed([]), listed(['a@example.com']), OK])['error']);
        same('S1-Remove-a@example.com', changes($p)[1]);
        same('[errNotSent] [errGeneric]  [errStillOpen]', $p->mail('me@example.com, a@example.com', '', '', [listed(), [0, null], listed(), listed(['a@example.com', 'me@example.com']), OK])['error'], 'the user is on the mail too');

        foreach ([[[0, null]], [[200, ['items' => []]]], [[401, null]]] as $answers) {
            $p = signed_in();
            $p->run('share', SHARE, [MADE]);
            same(true, $p->mail('b@example.com', '', '', $answers)['abort']);
            same([], changes($p));
        }
        same('[errNotSent] [errSignIn]', $p->mail('b@example.com')['error'], 'signed out');
    },
    'sending: two links, and nothing is opened when one of them is gone' => function () {
        $p = signed_in();
        $p->run('share', SHARE, [MADE]);
        $p->run('share', ['_id' => 'f2'] + SHARE, [[201, ['link' => LINK, 'stamp' => 20261225101115]]]);
        same('[errNotSent] [errShareOver]', $p->mail('a@example.com', '', '', [listed()], ['_message' => LINK . ' ' . strtr(LINK, ['101112' => '101115', 'ZjE' => 'ZjI'])])['error']);
        same([], changes($p));
    },
    'sending: a mail the mail server refuses closes its shares again' => function () {
        $p = signed_in();
        $p->run('share', SHARE, [MADE]);
        same('smtp', $p->mail('a@example.com', '', '', [listed(), OK, OK, listed(['a@example.com']), OK], [], 'message_send_error')['error']);
        same('S1-Remove-a@example.com', changes($p)[2]);
        same(false, $p->mail('b@example.com', '', '', [], ['_message' => 'link taken out'])['abort'], 'already closed: nothing to ask');

        $p->run('share', SHARE, [MADE]);
        same('[errStillOpen]', $p->mail('a@example.com', '', '', [listed(), OK, OK, [500, null], [500, null]], [], 'message_send_error')['error']);
        same(false, $p->mail('b@example.com', '', '', [listed(['a@example.com']), OK], ['_message' => 'link taken out'])['abort']);
        same(['S1-Remove-a@example.com'], changes($p), 'closed on the next try');
    },
    'sending: a mail that goes nowhere without a word leaves its shares closed' => function () {
        $p = signed_in();
        $p->run('share', SHARE, [MADE]);
        $p->mail('a@example.com', '', '', [listed(), OK, OK, listed(['a@example.com']), OK], [], null);
        same('S1-Remove-a@example.com', changes($p)[2]);
        same(true, $p->mail('a@example.com', '', '', [], [], null, true)['abort'], 'stopped by another plugin: nothing is opened');
    },
    'sending: a link past its expiry stops the mail' => function () {
        $p = signed_in();
        $p->run('share', SHARE, [MADE]);
        foreach (['-1 minute' => true, '+1 minute' => false] as $when => $stopped) {
            $list = listed();
            $list[1]['items'][2]['expiresOn'] = gmdate('Y-m-d\TH:i:s', strtotime($when)); // UTC, also without a Z
            same($stopped, $p->mail('a@example.com', '', '', $stopped ? [$list] : [$list, OK, OK])['abort'], $when);
        }
    },
    'sending: a link taken out of the mail gives no one access' => function () {
        $p = signed_in();
        $p->run('share', SHARE, [MADE]);
        same(false, $p->mail('b@example.com', '', '', [], ['_message' => 'no link'])['abort']);
        same([], $p->calls);
        $p->run('share', SHARE, [MADE]);
        same(false, $p->mail('b@example.com', '', '', [], ['_message' => '20261225101112 quoted digits'])['abort']);
        same([], $p->calls, 'the stamp alone is no link');
        $p->run('share', SHARE, [MADE]);
        same(true, $p->mail('b@example.com', '', '', [[500, null]], ['_message' => '', '_pgpmime' => 'x'])['abort'], 'an encrypted body');
    },
    'sending: a link written another way in the body is still followed' => function () {
        foreach ([rawurlencode(LINK), str_replace('/', '&#x2F;', LINK), str_replace('/', '&#47;', rawurlencode(LINK))] as $written) {
            $p = signed_in();
            $p->run('share', SHARE, [MADE]);
            same(false, $p->mail('a@example.com', '', '', [listed(), OK, OK], ['_message' => $written])['abort']);
            same('S1-Add-a@example.com', changes($p)[1]);
        }
    },
    'sending: a mail does not go out with a link of another window that is still closed' => function () {
        $draft = function ($mode = 'draft', $signed_in = true) {
            $p = $signed_in ? signed_in() : plugin();
            $_SESSION['compose_data_c1']['mode'] = $mode;
            rcmail::$me->session->stored = $_SESSION;
            return $p;
        };
        foreach ([LINK, rawurlencode(LINK), str_replace('members/', 'members/password/', LINK), str_replace('members/', 'folder/members/', LINK), str_replace('/', '&#x2F;', LINK)] as $link) {
            $p = $draft();
            same('[errNotSent] [errClosedLink]', $p->mail('a@example.com', '', '', [listed()], ['_message' => $link])['error']);
            same([], changes($p));
        }
        same(true, $draft('edit')->mail('a@example.com', '', '', [listed([])])['abort'], 'closed after a failed send');
        same('[errNotSent] [errShareOver]', $draft()->mail('a@example.com', '', '', [[200, ['items' => []]], listed()])['error'], 'turned off since');
        same('[errNotSent] [errSignIn]', $draft('draft', false)->mail('a@example.com')['error'], 'signed out: it cannot be told');

        $p = $draft();
        same(false, $p->mail('b@example.com', '', '', [listed(['a@example.com'])])['abort'], 'a link sent earlier stays with its people');
        same([], changes($p));
        same(false, $draft()->mail('b@example.com', '', '', [[200, ['items' => []]], [200, ['items' => []]]])['abort'], "someone else's link");
        same(false, $draft('draft', false)->mail('b@example.com', '', '', [], ['_message' => 'no link'])['abort']);
        same(false, $draft('reply', false)->mail('b@example.com')['abort'], 'signed out, a link quoted in a reply asks nothing');
        same(false, $draft('reply')->mail('b@example.com', '', '', [[500, null]])['abort'], 'nor does it wait for a server that is away');
        same(false, $draft('reply')->mail('b@example.com', '', '', [listed(['a@example.com'])])['abort']);
        same(false, $draft('reply')->mail('b@example.com', '', '', [[200, ['items' => []]]])['abort'], 'one call for a link of someone else');
        same(true, $draft('')->mail('b@example.com', '', '', [listed()])['abort'], 'a note that got lost, or a pasted link');

        // a link inserted into the opened draft is noted as in any mail
        $p = $draft();
        $p->run('share', SHARE, [MADE]);
        same(false, $p->mail('a@example.com', '', '', [listed(), OK, OK])['abort']);
    },
    'sending: a domain Roundcube rewrote is the same person' => function () {
        $p = signed_in();
        $p->run('share', SHARE, [MADE]);
        same(false, $p->mail('anna@xn--mller-kva.de', 'b@xn--bad.de, anna@müller.de', '', [listed(), OK, OK])['abort']);
        same('S1-Add-anna@müller.de,b@xn--bad.de', changes($p)[1]);
    },
    'a domain in place of an address does not share with everyone there' => function () {
        $p = signed_in();
        foreach (['@example.com' => '<@example.com>', "\u{A0}@example.com" => "<\u{A0}@example.com>"] as $typed => $sent) {
            $p->run('share', SHARE, [MADE]);
            same(true, $p->mail($typed, '', '', [listed(), OK, [400, ['code' => 'RECIPIENT_INVALID', 'entry' => $sent]], listed([])])['abort']);
            same("S1-Add-{$sent}", changes($p)[1]);
            $_SESSION = array_diff_key($_SESSION, array_flip(preg_grep('/^abrdrive_share/', array_keys($_SESSION))));
            rcmail::$me->session->stored = $_SESSION;
        }
    },
    'sending: a token renewed on the way keeps the mail and the share list' => function () {
        $p = signed_in();
        $p->run('share', SHARE, [MADE]);
        state(['expires' => 0]);
        same(false, $p->mail('b@example.com', '', '', [tokens('T2'), listed(), OK, OK])['abort']);
        same('R-T2', state()['refresh']);
    },
    'sending: a token renewed after the page is out loses neither itself nor the mark on a share that may be open' => function () {
        $p = signed_in();
        $p->run('share', SHARE, [MADE]);
        rcmail::$me->at_end[] = function () { // the token runs out between the two looks at the share
            $old = rcmail::$me->encrypt(json_encode(['expires' => 0] + state()));
            $_SESSION['abrdrive'] = rcmail::$me->session->stored['abrdrive'] = $old;
        };
        $p->mail('a@example.com', '', '', [listed(), OK, [0, null], listed([]), tokens('T2'), listed([])]);
        same('R-T2', state()['refresh']);
        same([true, true], array_slice($p->locked, -2), 'the lock is held until Roundcube has written the session');
        same(false, $p->mail('b@example.com', '', '', [listed(['a@example.com']), OK], ['_message' => 'link taken out'])['abort']);
        same(['S1-Remove-a@example.com'], changes($p), 'looked at again');
    },
    'sending: other mails and shares for anyone ask nothing' => function () {
        $p = signed_in();
        $_SESSION['compose_data_c2'] = ['id' => 'c2'];
        rcmail::$me->session->stored = $_SESSION;
        $p->run('share', ['_compose' => 'c2'] + SHARE, [MADE]);
        $p->run('share', ['_audience' => 'anyone'] + SHARE, [MADE]);
        same(false, $p->mail('b@example.com', '', '', [], ['_message' => str_replace('members', 'public', LINK)])['abort']);
        same(1, count(preg_grep('/^abrdrive_share_c2_/', array_keys(rcmail::$me->session->stored))), "the other window's share stays");
        same(['error' => 'errGeneric'], $p->run('share', ['_compose' => 'c3'] + SHARE), 'no such window: no share');
    },
    'a share for anyone with the link names no one' => function () {
        $p = signed_in();
        $p->run('share', ['_audience' => 'anyone'] + SHARE, [[200, ['link' => 'https://app.example.com/s']]]);
        same(false, $p->calls[0][2]['json']['forMembersOnly']);
        same(false, isset($p->calls[0][2]['json']['recipients']) || isset($p->calls[0][2]['json']['password']));
    },
    'a folder for anyone with the link needs a password' => function () {
        $p = signed_in();
        $folder = ['_audience' => 'anyone', '_folder' => '1'] + SHARE;
        same(['error' => 'needPassword'], $p->run('share', $folder), 'before any call');
        $ok = [[200, ['link' => 'https://app.example.com/s']]];
        same('https://app.example.com/s', $p->run('share', ['_password' => 'p'] + $folder, $ok)['link']);
        same(LINK, $p->run('share', ['_folder' => '1'] + SHARE, [MADE])['link'], 'people need none');
        same(['error' => 'needPassword'], $p->run('share', ['_audience' => 'anyone'] + SHARE, [[400, ['code' => 'FOLDER_PASSWORD_REQUIRED']]]), 'the server says so');
    },
    'shares that are not made' => function () {
        $p = signed_in();
        same(['error' => 'errExpiry'], $p->run('share', ['_expires' => '2020-01-01T00:00:00Z'] + SHARE));
        same(['error' => 'errExpiry'], $p->run('share', ['_expires' => ''] + SHARE));
        same(['error' => 'errNoEmail'], $p->run('share', SHARE, [[400, ['code' => 'RECIPIENT_INVALID', 'entry' => 'made-up']]]), 'an account that signs in by phone');
        same(['error' => 'errTooMany'], $p->run('share', SHARE, [[400, ['code' => 'RECIPIENTS_TOO_MANY']]]));
        same(['error' => 'errShareLicence'], $p->run('share', SHARE, [[402, null]]));
        same(['error' => 'errEncrypted'], $p->run('share', SHARE, [[403, ['code' => 'ENCRYPTED']]]));
        same(['error' => 'errNoLink'], $p->run('share', SHARE, [[200, ['stamp' => 1]]]));
        same(['error' => 'errNoLink'], $p->run('share', SHARE, [[200, ['link' => 'javascript:alert(1)', 'stamp' => 1]]]));
        same(['error' => 'errNoLink'], $p->run('share', SHARE, [[200, ['link' => LINK]]]), 'without its stamp it could not be opened at send');
    },
    'save without terms: one upload, box before file, temp file gone' => function () {
        attachment();
        $p = signed_in();
        $_SESSION['abrdrive'] .= ' '; // still readable, but any new write would drop the mark
        rcmail::$me->session->stored = $_SESSION;
        $before = $_SESSION['abrdrive'];
        same(['name' => 'گزارش "x".pdf'], $p->run('save', SAVE, [[200, ['container' => 'me_box', 'showingDisclaimer' => false, 'maxRequestSizeInBytes' => '16']], [201, null]]));
        same($before, $_SESSION['abrdrive'], 'a save writes nothing to the session');
        [$method, $url, $options] = $p->calls[1];
        same(['POST', 'https://node.example.com/api/v1/files/upload'], [$method, $url]);
        same(['x-container' => 'me_box', 'Authorization' => 'Bearer ACCESS'], $options['headers']);
        same(['box', 'Mail/2026', 'file'], [$options['multipart'][0]['name'], $options['multipart'][0]['contents'], $options['multipart'][1]['name']]);
        same(['Content-Disposition' => 'form-data; name="file"; filename="گزارش %22x%22.pdf"', 'Content-Type' => 'application/pdf'], $options['multipart'][1]['headers']);
        same('attachment bytes', $p->file[1]);
        same(false, file_exists($p->file[0]), 'temp file');
    },
    'the temp file is gone after a refused upload too, and headers cannot be injected' => function () {
        attachment(['filename' => "a\r\nX: y\\", 'mimetype' => "text/plain\r\nX: y"]);
        $p = signed_in();
        same(['error' => 'errRefused'], $p->run('save', SAVE, [[200, ['showingDisclaimer' => false]], [400, null]]));
        same(false, file_exists($p->file[0]));
        same(['Content-Disposition' => 'form-data; name="file"; filename="a%0D%0AX: y%5C"', 'Content-Type' => 'application/octet-stream'], $p->calls[1][2]['multipart'][1]['headers']);
    },
    'terms on: nothing is sent without the tick, and the acceptance goes with the upload' => function () {
        attachment();
        $p = signed_in(['abrdrive_legal_url' => 'https://legal.example.com/']);
        $service = [200, ['container' => 'me_box', 'showingDisclaimer' => true]];
        same(['terms' => ['links' => ['terms' => 'https://legal.example.com/terms', 'disclaimer' => 'https://legal.example.com/disclaimer']]], $p->run('save', SAVE, [$service]));
        same(['name' => 'x (2).pdf'], $p->run('save', ['_accepted' => '1'] + SAVE, [$service, [201, ['id' => 'ACC']], [201, ['alias' => 'x (2).pdf']]]));
        same(['https://node.example.com/api/v1/services/current/upload-terms', ['uploads' => 1]], [$p->calls[1][1], $p->calls[1][2]['json']]);
        same('ACC', $p->calls[2][2]['headers']['x-upload-terms']);
        same(['error' => 'termsNotRecorded'], $p->run('save', ['_accepted' => '1'] + SAVE, [$service, [500, null]]), 'not recorded: no upload');
        same(['error' => 'errTerms'], $p->run('save', ['_accepted' => '1'] + SAVE, [$service, [201, ['id' => 'ACC']], [403, ['code' => 'UPLOAD_TERMS_NOT_ACCEPTED']]]));
        same(['terms' => ['links' => null]], signed_in()->run('save', SAVE, [[200, ['container' => 'me_box']]]), 'a service that does not say counts as on');
    },
    'saves that are not made' => function () {
        attachment();
        $p = signed_in();
        same(['error' => 'errTooLarge'], $p->run('save', SAVE, [[200, ['showingDisclaimer' => false, 'maxRequestSizeInBytes' => '15']]]));
        same(['error' => 'errGeneric'], $p->run('save', ['_part' => '1'] + SAVE), 'a part that is no attachment');
        same(['error' => 'openFolder'], $p->run('save', ['_box' => ''] + SAVE), 'the server keeps files in folders only');
        attachment(['mimetype' => 'message/rfc822']);
        same(['error' => 'itemNotSupported'], $p->run('save', SAVE));
    },
    'the request token is checked first, and only known actions run' => function () {
        $p = signed_in();
        same(['error' => 'errGeneric'], $p->run('token'));
        $_POST = [];
        rcmail::$me->action = 'plugin.abrdrive.signout';
        $p->action();
        same([['error' => 'errGeneric'], 'ACCESS'], [rcmail::$me->answer, state()['access']], 'an empty request');
        rcmail::$me->token_ok = false;
        try {
            $p->run('signout');
        } catch (LogicException $e) {
            same('request token refused', $e->getMessage());
            same('ACCESS', state()['access']);
            return;
        }
        throw new Exception('the action ran');
    },
    'every language has the same texts, and every text used exists' => function () {
        foreach (['en_US', 'fa_IR', 'ar', 'ms_MY'] as $file) {
            $labels = [];
            include __DIR__ . "/../localization/{$file}.inc";
            $all[$file] = $labels;
            same(array_keys($all['en_US']), array_keys($labels), $file);
            same([], array_keys(array_filter($labels, function ($text) { return trim($text) === ''; })), $file);
            same(1, preg_match('/^(?=.*\{terms\})(?=.*\{disclaimer\})/', $labels['termsCheck']), $file);
        }
        $code = file_get_contents(__DIR__ . '/../abrdrive.php') . file_get_contents(__DIR__ . '/../abrdrive.js');
        preg_match_all("/'((?:err|sign|terms|need|audience|follow|load|no|item|share|warn|open)[A-Z]\w+)'/", $code, $m);
        preg_match_all("/'abrdrive\.((?!js')\w+)'/", $code, $busy);
        same([], array_values(array_diff(array_unique(array_merge($m[1], $busy[1])), array_keys($all['en_US']))));
    },
];

$failed = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        echo "ok   {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL {$name}\n     {$e->getMessage()} (line {$e->getLine()})\n";
    }
}
echo PHP_VERSION . ': ' . (count($tests) - $failed) . " passed, {$failed} failed\n";
exit($failed ? 1 : 0);
