<?php

/**
 * AbrDrive for Roundcube
 *
 * Attach from AbrDrive: puts a share link the AbrDrive server made into the mail being written.
 * Save to AbrDrive: uploads one attachment of a received mail to a folder.
 *
 * @license MIT
 */
class abrdrive extends rcube_plugin
{
    public $task = 'mail';

    private const CLIENT_ID = 'abrdrive-device';
    // offline_access brings the refresh token
    private const SCOPE = 'email profile api offline_access';
    private const DEVICE_GRANT = 'urn:ietf:params:oauth:grant-type:device_code';
    private const PAGE_SIZE = 100;
    private const ACTIONS = ['signin', 'poll', 'signout', 'browse', 'share', 'save'];

    private $rcmail;
    private $lists = []; // the user's shares for people, as read while one mail is sent
    private $lock; // the open lock file of alone()
    private $ending = false; // the page is out, only shutdown functions still run

    public function init()
    {
        $this->rcmail = rcmail::get_instance();
        $this->load_config();

        foreach (self::ACTIONS as $name) {
            $this->register_action("plugin.abrdrive.{$name}", [$this, 'action']);
        }

        if ($this->rcmail->action == 'send') {
            $this->add_hook('message_before_send', [$this, 'before_send']);
            $this->add_hook('message_sent', [$this, 'after_send']);
            $this->add_hook('message_send_error', [$this, 'send_failed']);
        } elseif ($this->rcmail->action == 'compose') {
            $this->button('showurl', 'titleAttach', 'toolbar', 'link');
        } elseif (in_array($this->rcmail->action, ['show', 'preview'])) {
            $this->button('upload', 'title', 'attachmentmenu', 'link-menuitem');
        }
    }

    private function button($class, $label, $container, $type)
    {
        $this->add_texts('localization', true);
        $this->include_script('abrdrive.js');
        $this->add_button([
            'type' => $type,
            'command' => 'plugin.abrdrive',
            'label' => "abrdrive.{$label}",
            'title' => "abrdrive.{$label}",
            'class' => "{$class} disabled",
            'classact' => "{$class} active",
            'innerclass' => 'inner',
        ], $container);
    }

    /**
     * Every call from the browser comes through here: request token first, then one JSON answer.
     */
    public function action()
    {
        $this->rcmail->request_security_check(rcube_utils::INPUT_POST);
        // only alone() writes to the session: a slow save must not put old tokens back when it ends
        $this->rcmail->session->nowrite = true;

        $name = substr($this->rcmail->action, strlen('plugin.abrdrive.'));
        try {
            // Roundcube lets a request with an empty body pass its token check, so such a one is refused here
            $answer = $_POST && in_array($name, self::ACTIONS, true) ? $this->{$name}() : ['error' => 'errGeneric'];
        } catch (RuntimeException $e) {
            // the message is the key of the text the user is shown
            $answer = ['error' => $e->getMessage()];
        }

        $this->rcmail->output->command('plugin.abrdrive', $answer);
        $this->rcmail->output->send();
    }

    // ---- sign-in: OAuth device flow (RFC 8628) ----

    private function signin()
    {
        [$status, $body] = $this->http('POST', $this->address('identity_url') . '/connect/device', [
            'form_params' => ['client_id' => self::CLIENT_ID, 'scope' => self::SCOPE],
        ]);
        $url = $body['verification_uri_complete'] ?? $body['verification_uri'] ?? '';
        if ($status !== 200 || empty($body['device_code']) || empty($body['user_code']) || !self::is_web_url($url)) {
            throw new RuntimeException('errSignIn');
        }

        $interval = max(1, (int) ($body['interval'] ?? 5));
        $this->alone(function () use ($body, $interval) {
            $this->store([
                'device' => $body['device_code'],
                'interval' => $interval,
                'next' => time() + $interval,
                'until' => time() + (int) ($body['expires_in'] ?? 600),
            ]);
        });

        return ['code' => $body['user_code'], 'url' => $url, 'wait' => $interval];
    }

    /**
     * Asks Identity once whether the user has answered. The pace is kept here, whatever the browser does.
     */
    private function poll()
    {
        return $this->alone(function () {
            return $this->poll_once();
        });
    }

    private function poll_once()
    {
        $s = $this->session();
        if (!empty($s['access'])) {
            return ['done' => true]; // another tab or an earlier poll finished the sign-in
        }
        if (empty($s['device']) || time() >= $s['until']) {
            $this->store([]);
            throw new RuntimeException('errCodeExpired');
        }
        if (time() < $s['next']) {
            return ['wait' => $s['next'] - time()];
        }

        [$status, $body] = $this->http('POST', $this->address('identity_url') . '/connect/token', [
            'form_params' => ['grant_type' => self::DEVICE_GRANT, 'client_id' => self::CLIENT_ID, 'device_code' => $s['device']],
        ]);
        if ($status === 200) {
            $this->keep($body, []);
            return ['done' => true];
        }

        $error = $body['error'] ?? '';
        if ($error === 'authorization_pending' || $error === 'slow_down' || $status === 0 || $status >= 500) {
            if ($error !== 'authorization_pending') {
                $s['interval'] += 5;
            }
            $s['next'] = time() + $s['interval'];
            $this->store($s);
            return ['wait' => $s['interval']];
        }

        $this->store([]);
        $texts = ['access_denied' => 'errConsent', 'expired_token' => 'errCodeExpired'];
        throw new RuntimeException($texts[$error] ?? 'errSignIn');
    }

    // Identity has no address to end a token: this only deletes them here.
    private function signout()
    {
        $this->forget();
        return ['done' => true];
    }

    // With $token: only while that is still the token in use, not after another request renewed it.
    private function forget($token = null)
    {
        $this->alone(function () use ($token) {
            if ($token === null || $token === ($this->session()['access'] ?? null)) {
                $this->store([]);
            }
        });
    }

    /**
     * The access token, refreshed when it is about to run out.
     */
    private function token()
    {
        $s = $this->session();
        if (empty($s['access'])) {
            throw new RuntimeException('signedOut');
        }
        if (time() < $s['expires']) {
            return $s['access'];
        }

        return $this->alone(function () {
            return $this->renew();
        });
    }

    // Each renewal replaces the refresh token, so it runs one at a time.
    private function renew()
    {
        $s = $this->session();
        if (empty($s['access'])) {
            throw new RuntimeException('signedOut');
        }
        if (time() < $s['expires']) {
            return $s['access']; // another request renewed it while this one waited
        }

        [$status, $body] = $this->http('POST', $this->address('identity_url') . '/connect/token', [
            'form_params' => ['grant_type' => 'refresh_token', 'client_id' => self::CLIENT_ID, 'refresh_token' => $s['refresh']],
        ]);
        if ($status === 0 || $status >= 500) {
            throw new RuntimeException('errGeneric'); // Identity is away for now: the sign-in stays
        }
        if ($status !== 200) {
            $this->store([]);
            throw new RuntimeException('errSignIn');
        }

        return $this->keep($body, $s);
    }

    /**
     * Stores a token answer over the earlier session $s and gives the access token.
     * The email address is read from the access token, which Identity sends unencrypted.
     */
    private function keep($body, array $s)
    {
        $claims = explode('.', $body['access_token'] ?? '')[1] ?? '';
        $claims = json_decode((string) base64_decode(strtr($claims, '-_', '+/')), true);
        $email = $claims['email'] ?? $s['email'] ?? '';
        if (empty($body['access_token']) || !$email) {
            $this->store([]);
            throw new RuntimeException('errSignIn');
        }

        $this->store([
            'access' => $body['access_token'],
            'refresh' => $body['refresh_token'] ?? $s['refresh'] ?? '',
            'expires' => time() + (int) ($body['expires_in'] ?? 0) - 60,
            'email' => $email,
        ] + $s);

        return $body['access_token'];
    }

    // Runs $work with the session read afresh, one request at a time, and writes what it left in $key at once.
    // Everything else in this request's $_SESSION stays as it was: Roundcube's send action holds references into it.
    // Once the page is out PHP cannot start a session again, so then the write is left to Roundcube, which does it
    // after the shutdown functions, and the lock is kept until the request is over.
    // shortcut: the lock is a local file, so it holds on one web server; with several, sessions must be sticky.
    private function alone(callable $work, $key = 'abrdrive')
    {
        $this->lock = $this->lock ?: @fopen(rcube_utils::temp_filename('abrdrive' . sha1(session_id()), false, false), 'w');
        if (!$this->lock || !flock($this->lock, LOCK_EX)) {
            throw new RuntimeException('errGeneric');
        }

        $session = $this->rcmail->session;
        [$before, $nowrite] = [$_SESSION, $session->nowrite];
        try {
            $this->reload();
            try {
                return $work();
            } finally {
                $before[$key] = $_SESSION[$key] ?? '';
                if (!$this->ending) {
                    $this->reload(); // $work may have waited for Identity: what other requests stored since then stays
                    $_SESSION[$key] = $before[$key];
                    $session->nowrite = false;
                    $session->write_close();
                    $session->start();
                }
            }
        } finally {
            $_SESSION = $before;
            $session->nowrite = $nowrite;
            if (!$this->ending) {
                flock($this->lock, LOCK_UN);
            }
        }
    }

    private function reload()
    {
        if ($this->rcmail->config->get('session_storage') === 'php') {
            return; // PHP's own sessions are locked for the whole request, and Roundcube cannot reload them
        }
        $_SESSION = [];
        $this->rcmail->session->reload();
        if (!$_SESSION) {
            throw new RuntimeException('signedOut'); // logged out of Roundcube meanwhile: do not write it back
        }
    }

    // The sign-in lives in the Roundcube session only, encrypted. Call store() inside alone().
    private function session()
    {
        $s = json_decode((string) $this->rcmail->decrypt($_SESSION['abrdrive'] ?? ''), true);
        return is_array($s) ? $s : [];
    }

    private function store(array $s)
    {
        $_SESSION['abrdrive'] = $s ? $this->rcmail->encrypt(json_encode($s)) : '';
    }

    // ---- what the dialogs do ----

    private function browse()
    {
        $box = $this->input('_box');
        $page = max(0, (int) $this->input('_page'));

        // opening My Drive reads the account again, for the upload terms
        $service = $box === '' && $page === 0 ? $this->service() : null;
        $rows = $this->api('POST', "/api/v1/boxes/sub-boxes-files/skip/{$page}/take/" . self::PAGE_SIZE, ['json' => ['box' => $box]]);

        $answer = ['rows' => [], 'more' => count($rows) === self::PAGE_SIZE, 'email' => $this->session()['email']];
        foreach ($rows as $row) {
            $answer['rows'][] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'path' => empty($row['location']) ? $row['name'] : "{$row['location']}/{$row['name']}",
                'folder' => $row['type'] === 'BOX',
            ];
        }
        if ($service) {
            $answer['terms'] = $this->terms($service);
        }

        return $answer;
    }

    private function share()
    {
        $people = $this->input('_audience') !== 'anyone';
        $password = $this->input('_password');
        $expires = strtotime($this->input('_expires'));
        $compose = $this->input('_compose');

        if (!$expires || $expires <= time()) {
            throw new RuntimeException('errExpiry');
        }
        if (!$people && $password === '' && $this->input('_folder')) {
            throw new RuntimeException('needPassword');
        }

        if (empty($_SESSION["compose_data_{$compose}"]['id'])) {
            throw new RuntimeException('errGeneric'); // without it the share could not follow the recipients
        }

        $share = [
            'id' => $this->input('_id'),
            'forMembersOnly' => $people,
            'accessMode' => 'downloadOnly',
            'expiresOn' => gmdate('Y-m-d\TH:i:s.000\Z', $expires),
            'language' => $this->language(),
        ];
        if ($people) {
            // the user alone until the mail is sent: with no one named, the server lets every signed-in user in
            $share['recipients'] = [$this->session()['email'] ?? ''];
        }
        if ($password !== '') {
            $share['password'] = base64_encode($password); // as the AbrDrive web app sends it
        }

        [$status, $body] = $this->call('POST', '/api/v1/IOService/Proxy/Shares', ['json' => $share]);
        if ($status < 200 || $status > 299) {
            $refusal = self::share_refusal($status, $body);
            // the one address sent is the user's own: an account that signs in by phone has none the server takes
            return $refusal['error'] === 'errRecipient' ? ['error' => 'errNoEmail'] : $refusal;
        }
        // the server builds the link; the plugin only passes it on
        $link = $body['link'] ?? '';
        $stamp = (string) ($body['stamp'] ?? '');
        if (!self::is_web_url($link) || ($people && $stamp === '')) {
            throw new RuntimeException('errNoLink');
        }
        if ($people) {
            // a key of its own, not inside compose_data: a draft being saved right now would write that back without it
            $key = "abrdrive_share_{$compose}_" . uniqid();
            $this->alone(function () use ($key, $share, $stamp) {
                $_SESSION[$key] = ['file' => $share['id'], 'stamp' => $stamp, 'open' => false];
            }, $key);
        }

        return ['link' => $link];
    }

    private function save()
    {
        if ($this->input('_box') === '') {
            throw new RuntimeException('openFolder'); // the server refuses it, but only after the terms are recorded
        }
        $message = new rcube_message($this->input('_uid'), $this->input('_mbox'));
        $part = null;
        foreach ((array) $message->attachments as $attachment) {
            if ((string) $attachment->mime_id === $this->input('_part')) {
                $part = $attachment;
            }
        }
        if (!$part) {
            throw new RuntimeException('errGeneric');
        }
        if ($part->mimetype === 'message/rfc822') {
            throw new RuntimeException('itemNotSupported');
        }

        // read live: an administrator may have turned the terms on since the dialog opened
        $service = $this->service();
        $terms = $this->terms($service);
        if ($terms && !$this->input('_accepted')) {
            return ['terms' => $terms];
        }

        $file = tmpfile(); // PHP removes it when it is closed or the request ends, a fatal error included
        try {
            if (!$file || !$message->get_part_body($part->mime_id, false, 0, $file)) {
                throw new RuntimeException('errGeneric');
            }
            if (isset($service['maxRequestSizeInBytes']) && fstat($file)['size'] > (int) $service['maxRequestSizeInBytes']) {
                throw new RuntimeException('errTooLarge');
            }

            $headers = [];
            if ($terms) {
                [, $acceptance] = $this->call('POST', '/api/v1/services/current/upload-terms', ['json' => ['uploads' => 1]]);
                if (empty($acceptance['id'])) {
                    throw new RuntimeException('termsNotRecorded');
                }
                $headers['x-upload-terms'] = $acceptance['id'];
            }

            $name = rcmail_action_mail_index::attachment_name($part);
            $type = preg_match('~^[\w.+-]+/[\w.+-]+$~D', $part->mimetype) ? $part->mimetype : 'application/octet-stream';
            $saved = $this->api('POST', '/api/v1/files/upload', [
                'headers' => $headers,
                // the box field must come before the file
                'multipart' => [
                    ['name' => 'box', 'contents' => $this->input('_box')],
                    ['name' => 'file', 'contents' => $file, 'headers' => [
                        // set here because the name comes from the mail: quoted as browsers do, and the backslash too
                        'Content-Disposition' => 'form-data; name="file"; filename="' . strtr($name, ['\\' => '%5C', '"' => '%22', "\r" => '%0D', "\n" => '%0A']) . '"',
                        'Content-Type' => $type,
                    ]],
                ],
                'expect' => false,
                'timeout' => 600,
            ]);
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }

        return ['name' => $saved['alias'] ?? $name]; // the server renames a file whose name is taken
    }

    // ---- a mail is sent: its shares for people, until then for the user alone, are opened to To, Cc and Bcc ----

    /**
     * Roundcube calls this once before a mail goes out, not for a draft. When a share cannot be opened to
     * exactly its people, it is closed again, the mail is not sent and Roundcube shows the error in the compose window.
     */
    public function before_send($args)
    {
        if ($args['abort'] ?? false) {
            return $args; // another plugin has stopped this mail
        }
        // Roundcube can still give up without a word: at the end of the request, what no message_sent has settled is closed
        $this->rcmail->add_shutdown_function(function () {
            $this->ending = true;
            $this->close();
        });

        $headers = $args['message']->headers();
        $people = self::addresses(array_merge((array) $args['mailto'], [$headers['Cc'] ?? '', $headers['Bcc'] ?? '']));
        // without To and Cc Roundcube puts "undisclosed-recipients:;" there
        $people = self::sorted(array_filter($people, function ($address) { return strpos($address, '@') !== false; }));

        try {
            $answer = $this->follow($people);
        } catch (RuntimeException $e) {
            $answer = ['error' => $e->getMessage()];
        }
        if (!$answer) {
            return $args;
        }

        $closed = $this->close();
        $this->add_texts('localization');
        $reason = $answer['error'] === 'signedOut' ? 'errSignIn' : $answer['error'];
        $text = $this->gettext('errNotSent') . ' ' . $this->gettext($reason) . ' ' . ($answer['entry'] ?? '')
            . ($closed ? '' : ' ' . $this->gettext('errStillOpen'));

        // the browser shows it as HTML
        return ['abort' => true, 'result' => false, 'error' => rcube::Q(trim($text))] + $args;
    }

    public function after_send($args)
    {
        foreach ($this->shares() as $key) {
            $this->rcmail->session->remove($key);
        }

        return $args;
    }

    // The mail server refused the mail after its shares were opened.
    public function send_failed($args)
    {
        if (!$this->close()) {
            $this->add_texts('localization');
            $args['error'] = rcube::Q($this->gettext('errStillOpen'));
        }

        return $args;
    }

    // The session keys of the shares for people made in the compose window this mail is sent from.
    private function shares()
    {
        $prefix = 'abrdrive_share_' . rcube_utils::get_input_string('_id', rcube_utils::INPUT_GPC) . '_';
        return array_filter(array_keys($_SESSION), function ($key) use ($prefix) { return strpos($key, $prefix) === 0; });
    }

    // Gives nothing when every share linked in the mail has exactly $people, else the server's refusal.
    private function follow(array $people)
    {
        // however the editor wrote the link
        $body = rawurldecode(html_entity_decode($this->input('_message')));
        $this->refuse_unnoted($body);

        $todo = $found = [];
        foreach ($this->shares() as $key) {
            // the link holds the stamp and the file id; an encrypted body cannot be read, so its links count as there
            $file = rtrim(strtr(base64_encode(strtolower($_SESSION[$key]['file'])), '+/', '-_'), '=');
            $there = isset($_POST['_pgpmime']) || (strpos($body, $_SESSION[$key]['stamp']) !== false && strpos($body, $file) !== false);
            if ($there || $_SESSION[$key]['open']) {
                $todo[$key] = $there ? $people : []; // a link taken out after a failed try: no one
            }
        }
        // all are looked up before the first is opened
        foreach ($todo as $key => $list) {
            $found[$key] = $this->find($_SESSION[$key]['file'], $_SESSION[$key]['stamp']);
            $expires = $found[$key]['expiresOn'] ?? null; // the list of active shares holds expired ones too
            if ($list && (!$found[$key] || ($expires && date_create($expires, new DateTimeZone('UTC')) < date_create()))) {
                throw new RuntimeException('errShareOver');
            }
        }
        foreach ($todo as $key => $list) {
            if ($refusal = $this->change($key, $found[$key], $list)) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * Stops a mail whose link leads to a share still closed that this window has no note of: a draft opened again,
     * or a link pasted from another window. It is not opened from the link alone, as the text can quote someone else's mail.
     * A share already open to people came with an earlier mail, and one not in the list is someone else's.
     */
    private function refuse_unnoted($body)
    {
        $id = rcube_utils::get_input_string('_id', rcube_utils::INPUT_GPC);
        $draft = in_array($_SESSION["compose_data_{$id}"]['mode'] ?? '', ['draft', 'edit'], true);
        if (!$draft && empty($this->session()['access'])) {
            return;
        }
        $noted = array_map(function ($key) { return $_SESSION[$key]['stamp']; }, $this->shares());

        // the server's link: /download/[folder/]members/[password/]stamp/node/file/name, the last three in base64url
        preg_match_all('~/download/(?:folder/)?members/(?:password/)?(\d+)/[\w-]+/([\w-]+)/~', $body, $links, PREG_SET_ORDER);
        foreach ($links as [, $stamp, $file]) {
            if (in_array($stamp, $noted, true)) {
                continue;
            }
            $file = (string) base64_decode(strtr($file, '-_', '+/'));
            try {
                $share = $this->find($file, $stamp);
                $over = $draft && !$share && $this->find($file, $stamp, 'false');
            } catch (RuntimeException $e) {
                if ($draft) {
                    throw $e;
                }
                return; // a link quoted in a reply must not stop it while AbrDrive is away
            }
            if ($share && $this->only_mine($share)) {
                throw new RuntimeException('errClosedLink');
            }
            if ($over) {
                throw new RuntimeException('errShareOver');
            }
        }
    }

    // The create answer has no id: a share is found by its file and stamp.
    // shortcut: among the user's 100 newest shares for people; page through when older drafts matter.
    private function find($file, $stamp, $active = 'true')
    {
        $this->lists[$active] = $this->lists[$active]
            ?? $this->api('GET', "/api/v1/IOService/Proxy/Shares/Files/Skip/0/Take/100/Type/10/IsActive/{$active}/Stat");
        foreach ($this->lists[$active]['items'] ?? [] as $item) {
            if (strcasecmp($item['fileId'], $file) === 0 && (string) $item['stamp'] === $stamp) {
                return $item;
            }
        }

        return null;
    }

    // Makes $people the ones who can open the share $found, noted under $key. Gives the server's refusal, or nothing.
    private function change($key, $found, array $people)
    {
        $_SESSION[$key]['open'] = true; // until the server has said otherwise
        $has = self::sorted($found['recipients'] ?? []);
        // Remove first: a refused Add must not leave someone taken off the mail on the share
        foreach (['Remove' => array_diff($has, $people), 'Add' => array_diff($people, $has)] as $change => $addresses) {
            if (!$addresses) {
                continue;
            }
            [$status, $body] = $this->call('PUT', "/api/v1/IOService/Proxy/Shares/{$found['id']}/Recipients/{$change}", ['json' => array_values($addresses)]);
            if ($status < 200 || $status > 299) {
                if ($change === 'Add' && ($status === 0 || $status >= 500)) {
                    $_SESSION[$key]['open'] = 'unsure'; // the server may still be adding them
                }
                return self::share_refusal($status, $body);
            }
        }
        $_SESSION[$key]['open'] = (bool) $people;

        return null;
    }

    // The mail did not go out: no one but the user may open its shares. False when one may still be open.
    private function close()
    {
        $this->lists = [];
        $closed = true;
        foreach ($this->shares() as $key) {
            if (!$_SESSION[$key]['open']) {
                continue;
            }
            try {
                $found = $this->find($_SESSION[$key]['file'], $_SESSION[$key]['stamp']);
                if ($_SESSION[$key]['open'] === 'unsure' && $this->only_mine($found)) {
                    $closed = false; // looked at again at the end of the request
                    continue;
                }
                $closed = !$this->change($key, $found, []) && $closed;
            } catch (RuntimeException $e) {
                $closed = false;
            }
        }

        return $closed;
    }

    // Whether no one but the user can open the share.
    private function only_mine($share)
    {
        return !array_diff(self::sorted($share['recipients'] ?? []), [mb_strtolower($this->session()['email'] ?? '')]);
    }

    private static function sorted(array $addresses)
    {
        $addresses = array_map('mb_strtolower', array_values($addresses));
        sort($addresses);

        return $addresses;
    }

    // Address fields as one list: each address once, first spelling kept.
    private static function addresses(array $fields)
    {
        $out = [];
        foreach ($fields as $field) {
            foreach (rcube_mime::decode_address_list($field, null, false) as $entry) {
                // a name without an address is refused, and named, by the server
                $address = $entry['mailto'] ?: $entry['name'];
                // Roundcube sends to the xn-- form of a typed domain with other letters: one form for both
                $address = rcube_utils::idn_to_utf8($address) ?: $address;
                // the server reads "@example.com" as everyone there: in brackets it is refused, and named
                $address = preg_replace('/^[\s\pZ]*@.*/su', '<$0>', $address) ?? $address; // the server trims these spaces
                $out += [mb_strtolower($address) => $address];
            }
        }
        unset($out['']);

        return $out;
    }

    private static function share_refusal($status, $body)
    {
        $codes = [
            'FOLDER_PASSWORD_REQUIRED' => 'needPassword',
            'RECIPIENTS_TOO_MANY' => 'errTooMany',
            'RECIPIENTS_NOT_ALLOWED' => 'errNotAllowed',
            'RECIPIENT_INVALID' => 'errRecipient',
            'RECIPIENT_DUPLICATE' => 'errRecipient',
            'RECIPIENT_DOMAIN_BLOCKED' => 'errRecipient',
        ];
        $key = $codes[$body['code'] ?? ''] ?? self::error_key($status, $body);
        // the upload texts for these two would misname a share
        $key = ['errLicence' => 'errShareLicence', 'errRefused' => 'errGeneric'][$key] ?? $key;

        return ['error' => $key] + ($key === 'errRecipient' ? ['entry' => $body['entry'] ?? ''] : []);
    }

    // false when the account asks for no upload terms; else the pages to link, empty when none are configured.
    private function terms(array $service)
    {
        if (($service['showingDisclaimer'] ?? true) === false) {
            return false;
        }
        $base = self::server_url($this->rcmail->config->get('abrdrive_legal_url'));

        return ['links' => $base ? ['terms' => "{$base}/terms", 'disclaimer' => "{$base}/disclaimer"] : null];
    }

    private function language()
    {
        $code = substr($_SESSION['language'] ?? '', 0, 2);
        return in_array($code, ['en', 'fa', 'ar', 'ms']) ? $code : 'en';
    }

    private function input($name)
    {
        // true: a password or a folder name may hold < or >; output is escaped where it is shown
        return rcube_utils::get_input_string($name, rcube_utils::INPUT_POST, true);
    }

    // ---- the AbrDrive server ----

    // The user's space on their node; the first call after sign-in also asks which node that is.
    private function service()
    {
        $s = $this->session();
        if (empty($s['node'])) {
            $balancer = $this->address('nodebalancer_url');
            if (self::drops_https($this->address('identity_url'), $balancer)) {
                throw new RuntimeException('errNotConfigured');
            }
            $email = $s['email'] ?? '';
            [$status, $body] = $this->send('POST', "{$balancer}/Selection/Assign/" . rawurlencode($email), []);
            $node = self::server_url($body['url'] ?? null);
            if ($status !== 200 || !$node || self::drops_https($balancer, $node)) {
                throw new RuntimeException('errNoNode');
            }
            $this->remember('node', $node);
        }

        $service = $this->api('GET', '/api/v1/services/current');
        $container = $service['container'] ?? '';
        if ($container !== ($this->session()['container'] ?? null)) {
            $this->remember('container', $container);
        }

        return $service;
    }

    private function remember($name, $value)
    {
        $this->alone(function () use ($name, $value) {
            $s = $this->session();
            if (!empty($s['access'])) { // not after a sign-out
                $this->store([$name => $value] + $s);
            }
        });
    }

    // A call to the user's node that must succeed.
    private function api($method, $path, array $options = [])
    {
        [$status, $body] = $this->call($method, $path, $options);
        if ($status < 200 || $status > 299) {
            throw new RuntimeException(self::error_key($status, $body));
        }

        return (array) $body;
    }

    private function call($method, $path, array $options = [])
    {
        $s = $this->session();
        if (empty($s['node'])) {
            throw new RuntimeException('signedOut');
        }
        if (!empty($s['container'])) {
            $options['headers']['x-container'] = $s['container'];
        }

        return $this->send($method, $s['node'] . $path, $options);
    }

    private function send($method, $url, array $options)
    {
        $token = $this->token();
        $options['headers']['Authorization'] = 'Bearer ' . $token;
        $answer = $this->http($method, $url, $options);
        if ($answer[0] === 401) {
            $this->forget($token);
            throw new RuntimeException('errSignIn');
        }

        return $answer;
    }

    // The only place that talks to the network; tests replace it. Status 0: no answer.
    protected function http($method, $url, array $options)
    {
        try {
            $response = $this->rcmail->get_http_client()->request($method, $url, $options + ['http_errors' => false, 'allow_redirects' => false, 'timeout' => 30]);
            return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
        } catch (GuzzleHttp\Exception\GuzzleException $e) {
            // host only: the address can hold the user's email
            rcube::raise_error(['code' => 500, 'message' => 'AbrDrive: no answer from ' . parse_url($url, PHP_URL_HOST)], true, false);
            return [0, null];
        }
    }

    private static function error_key($status, $body)
    {
        $code = $body['code'] ?? '';
        if ($status === 403) {
            return ['UPLOAD_TERMS_NOT_ACCEPTED' => 'errTerms', 'ENCRYPTED' => 'errEncrypted'][$code] ?? 'errDenied';
        }
        $keys = [400 => 'errRefused', 402 => 'errLicence', 404 => 'errGone', 413 => 'errTooLarge'];

        return $keys[$status] ?? 'errGeneric';
    }

    // A server address from the administrator's configuration.
    private function address($name)
    {
        $url = self::server_url($this->rcmail->config->get("abrdrive_{$name}"));
        if (!$url) {
            throw new RuntimeException('errNotConfigured');
        }

        return $url;
    }

    // An http(s) address with no user name, query or fragment, without its last slash; null for anything else.
    private static function server_url($value)
    {
        $value = is_string($value) ? rtrim(trim($value), '/') : '';
        $parts = self::is_web_url($value) ? parse_url($value) : [];

        return $parts && !array_diff(array_keys($parts), ['scheme', 'host', 'port', 'path']) ? $value : null;
    }

    // Tokens go to every address: none may be http when the one before it is https.
    private static function drops_https($from, $to)
    {
        return stripos($from, 'https:') === 0 && stripos($to, 'https:') !== 0;
    }

    private static function is_web_url($value)
    {
        return is_string($value) && preg_match('~^https?://[^\s/?#]~i', $value) && filter_var($value, FILTER_VALIDATE_URL);
    }
}
