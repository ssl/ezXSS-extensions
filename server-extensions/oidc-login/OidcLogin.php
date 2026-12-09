<?php
class OidcLogin
{
    const STATE_TTL = 600;

    /**
     * Defaults per provider id. Any other id is a generic OpenID Connect provider.
     */
    private static $presets = array(
        'microsoft' => array(
            'label'          => 'Microsoft',
            'username_claim' => 'preferred_username',
            'roles_claim'    => 'roles',
        ),
        'google' => array(
            'label'          => 'Google',
            'issuer'         => 'https://accounts.google.com',
            'issuer_alias'   => 'accounts.google.com',
            'username_claim' => 'email',
            'open'           => true,
        ),
        'keycloak' => array(
            'label'          => 'Keycloak',
            'username_claim' => 'preferred_username',
            'roles_claim'    => 'realm_access.roles',
        ),
    );

    private $provider;

    public function __construct(array $provider)
    {
        $this->provider = $provider;
    }

    /**
     * Every configured provider, in OIDC_PROVIDERS order.
     *
     * @return array
     */
    public static function providers()
    {
        $out = array();
        foreach (explode(',', (string) Config::get('OIDC_PROVIDERS', '')) as $id) {
            $provider = self::provider(trim($id));
            if ($provider !== null) {
                $out[] = $provider;
            }
        }
        return $out;
    }

    /**
     * The settings for one provider, or null when it is not enabled or incomplete.
     *
     * @param string $id
     * @return array|null
     */
    public static function provider($id)
    {
        $id = strtolower((string) $id);
        $enabled = array_map('trim', explode(',', strtolower((string) Config::get('OIDC_PROVIDERS', ''))));
        if (!preg_match('/^[a-z0-9]+$/', $id) || !in_array($id, $enabled, true)) {
            return null;
        }

        $preset = isset(self::$presets[$id]) ? self::$presets[$id] : array();
        $env = function ($key, $default = '') use ($id, $preset) {
            $value = Config::get('OIDC_' . strtoupper($id) . '_' . strtoupper($key));
            if ($value !== null && $value !== '') {
                return $value;
            }
            return isset($preset[$key]) ? $preset[$key] : $default;
        };

        $issuer = (string) $env('issuer');
        if ($issuer === '' && $id === 'microsoft' && $env('tenant') !== '') {
            $issuer = 'https://login.microsoftonline.com/' . rawurlencode((string) $env('tenant')) . '/v2.0';
        }
        if ($issuer === '' || (string) $env('client_id') === '') {
            return null;
        }

        return array(
            'id'             => $id,
            'label'          => (string) $env('label', ucfirst($id)),
            'issuer'         => rtrim($issuer, '/'),
            'client_id'      => (string) $env('client_id'),
            'client_secret'  => (string) $env('client_secret'),
            'username_claim' => (string) $env('username_claim', 'preferred_username'),
            'roles_claim'    => (string) $env('roles_claim'),
            'role_map'       => (string) $env('role_map'),
            'domains'        => array_values(array_filter(array_map('trim', explode(',', strtolower((string) $env('domains')))))),
            'auto_create'    => $env('auto_create', false) === true,
            'default_role'   => (string) $env('default_role', Role::BASE),
            'issuer_alias'   => isset($preset['issuer_alias']) ? $preset['issuer_alias'] : null,
            'open'           => !empty($preset['open']),
        );
    }

    /**
     * GET /sso/{provider} - send the browser to the provider's sign-in page.
     */
    public function start()
    {
        try {
            $meta = $this->discovery();
        } catch (Throwable $e) {
            $this->fail($e);
            return;
        }

        $state = bin2hex(random_bytes(32));
        $nonce = bin2hex(random_bytes(32));
        $verifier = $this->base64url(random_bytes(32));

        Cache::set($this->stateKey($state), array(
            'verifier' => $verifier,
            'nonce'    => $nonce,
            'exp'      => time() + self::STATE_TTL,
        ));

        setcookie($this->cookieName(), $state, array(
            'expires'  => time() + self::STATE_TTL,
            'path'     => $this->path(),
            'secure'   => $this->isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ));

        $query = http_build_query(array(
            'client_id'             => $this->provider['client_id'],
            'response_type'         => 'code',
            'redirect_uri'          => $this->redirectUri(),
            'scope'                 => 'openid profile email',
            'state'                 => $state,
            'nonce'                 => $nonce,
            'code_challenge'        => $this->base64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ));

        $this->redirect($meta['authorization_endpoint'] . '?' . $query);
    }

    /**
     * GET /sso/{provider}/callback - verify the response and sign the user in.
     */
    public function callback()
    {
        try {
            $user = $this->authenticate();
        } catch (Throwable $e) {
            $this->fail($e);
            return;
        }

        $ttl = (int) Config::get('SESSION_TTL', 604800);
        $issued = Token::issue($user['id'], 'session', null, $ttl > 0 ? $ttl : null);

        Log::event('logins', (int) $user['id'], 'Logged in as ' . $user['username'] . ' (' . $this->provider['label'] . ')', USER_IP);
        Hook::fire('auth.login', $user);

        $this->handoff($issued['raw']);
    }

    /**
     * Validate the callback and return the matching ezXSS user.
     *
     * @throws HttpException
     * @return array
     */
    private function authenticate()
    {
        if (!Security::rateLimit('oidc:ip:' . Security::normalizeRateIp(USER_IP), 20, 300)) {
            throw new HttpException(429, 'Too many sign-in attempts. Try again later.');
        }

        if (isset($_GET['error'])) {
            $detail = isset($_GET['error_description']) ? $_GET['error_description'] : $_GET['error'];
            throw new RuntimeException('Provider returned an error: ' . (is_string($detail) ? $detail : ''));
        }

        $state = isset($_GET['state']) && is_string($_GET['state']) ? $_GET['state'] : '';
        $code = isset($_GET['code']) && is_string($_GET['code']) ? $_GET['code'] : '';
        $cookie = isset($_COOKIE[$this->cookieName()]) ? (string) $_COOKIE[$this->cookieName()] : '';

        setcookie($this->cookieName(), '', array('expires' => 1, 'path' => $this->path()));

        if ($state === '' || $code === '' || !hash_equals($cookie, $state)) {
            throw new HttpException(401, 'Sign-in session expired, try again');
        }

        $key = $this->stateKey($state);
        $stored = Cache::get($key);
        Cache::forget($key);
        if (!is_array($stored) || (int) $stored['exp'] <= time()) {
            throw new HttpException(401, 'Sign-in session expired, try again');
        }

        $meta = $this->discovery();
        $tokens = $this->post($meta['token_endpoint'], array(
            'grant_type'    => 'authorization_code',
            'client_id'     => $this->provider['client_id'],
            'client_secret' => $this->provider['client_secret'],
            'code'          => $code,
            'redirect_uri'  => $this->redirectUri(),
            'code_verifier' => $stored['verifier'],
        ));
        if (empty($tokens['id_token']) || !is_string($tokens['id_token'])) {
            throw new RuntimeException('Token endpoint returned no id_token');
        }

        $claims = $this->verifyIdToken($tokens['id_token'], $meta, $stored['nonce']);

        return $this->resolveUser($claims);
    }

    /**
     * Check the id_token signature and claims, return the claims.
     *
     * @param string $jwt
     * @param array $meta
     * @param string $nonce
     * @return array
     */
    private function verifyIdToken($jwt, $meta, $nonce)
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new RuntimeException('Malformed id_token');
        }

        $header = json_decode($this->base64urlDecode($parts[0]), true);
        $claims = json_decode($this->base64urlDecode($parts[1]), true);
        if (!is_array($header) || !is_array($claims) || (isset($header['alg']) ? $header['alg'] : '') !== 'RS256') {
            throw new RuntimeException('Unsupported id_token');
        }

        $key = $this->signingKey($meta['jwks_uri'], isset($header['kid']) ? (string) $header['kid'] : '');
        $ok = openssl_verify($parts[0] . '.' . $parts[1], $this->base64urlDecode($parts[2]), $key, OPENSSL_ALGO_SHA256);
        if ($ok !== 1) {
            throw new RuntimeException('Invalid id_token signature');
        }

        $now = time();
        $aud = isset($claims['aud']) ? (array) $claims['aud'] : array();
        $checks = array(
            'iss'   => isset($claims['iss']) && in_array($claims['iss'], array($meta['issuer'], $this->provider['issuer_alias']), true),
            'aud'   => in_array($this->provider['client_id'], $aud, true),
            'azp'   => !isset($claims['azp']) || count($aud) === 1 || $claims['azp'] === $this->provider['client_id'],
            'exp'   => isset($claims['exp']) && (int) $claims['exp'] > $now - 60,
            'nbf'   => !isset($claims['nbf']) || (int) $claims['nbf'] <= $now + 60,
            'nonce' => isset($claims['nonce']) && hash_equals($nonce, (string) $claims['nonce']),
        );
        foreach ($checks as $name => $passed) {
            if (!$passed) {
                throw new RuntimeException('id_token ' . $name . ' check failed');
            }
        }

        return $claims;
    }

    /**
     * Map the token claims to an ezXSS user, creating one when allowed.
     *
     * @param array $claims
     * @throws HttpException
     * @return array
     */
    private function resolveUser($claims)
    {
        $p = $this->provider;

        $value = $this->claim($claims, $p['username_claim']);
        $username = is_string($value) ? strtolower(trim($value)) : '';
        if ($username === '' || strlen($username) > 60) {
            throw new HttpException(401, 'Your ' . $p['label'] . ' account has no usable username');
        }

        if ($p['username_claim'] === 'email' && isset($claims['email_verified']) && $claims['email_verified'] !== true && $claims['email_verified'] !== 'true') {
            throw new HttpException(401, 'Your ' . $p['label'] . ' email address is not verified');
        }

        if ($p['domains']) {
            $domain = (string) substr((string) strrchr($username, '@'), 1);
            $hd = isset($claims['hd']) ? strtolower((string) $claims['hd']) : null;
            if (!in_array($domain, $p['domains'], true) || ($p['id'] === 'google' && !in_array($hd, $p['domains'], true))) {
                throw new HttpException(403, $username . ' is not allowed to sign in');
            }
        }

        $user = User::findByUsername($username);
        if (!$user && $p['auto_create']) {
            if ($p['open'] && !$p['domains']) {
                throw new RuntimeException('Refusing to create accounts for any ' . $p['label'] . ' user, set OIDC_' . strtoupper($p['id']) . '_DOMAINS');
            }
            $id = User::createUser($username, bin2hex(random_bytes(32)), $this->roleFor($claims));
            $user = User::find($id);
            Hook::fire('user.created', $user);
        }

        if (!$user) {
            throw new HttpException(403, 'No ezXSS account for ' . $username);
        }
        if (User::isBanned($user)) {
            throw new HttpException(403, 'This account is disabled');
        }

        return $user;
    }

    /**
     * Pick the role for a new user from the provider roles in ROLE_MAP.
     *
     * @param array $claims
     * @return string
     */
    private function roleFor($claims)
    {
        $granted = $this->provider['roles_claim'] !== '' ? (array) $this->claim($claims, $this->provider['roles_claim']) : array();
        foreach (explode(',', $this->provider['role_map']) as $pair) {
            $pair = array_map('trim', explode('=', $pair, 2));
            if (count($pair) === 2 && in_array($pair[0], $granted, true) && $this->roleExists($pair[1])) {
                return $pair[1];
            }
        }
        $default = $this->provider['default_role'];
        return $this->roleExists($default) ? $default : Role::BASE;
    }

    private function roleExists($name)
    {
        return $name === 'admin' || $name === Role::BASE || Role::exists($name);
    }

    /**
     * Read a claim by dot path, for example realm_access.roles.
     *
     * @param array $claims
     * @param string $path
     * @return mixed
     */
    private function claim($claims, $path)
    {
        $value = $claims;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }
        return $value;
    }

    /**
     * Log the cause and send the browser back to the login screen with a safe message.
     *
     * @param Throwable $e
     */
    private function fail($e)
    {
        error_log('ezXSS OIDC login (' . $this->provider['id'] . '): ' . $e->getMessage());
        $message = ($e instanceof HttpException) ? $e->getMessage() : $this->provider['label'] . ' sign-in failed';
        $this->redirect('/' . Config::panelPath() . '#sso-error=' . rawurlencode($message));
    }

    /**
     * Hand the session token to the panel through sessionStorage.
     *
     * @param string $token
     */
    private function handoff($token)
    {
        $nonce = base64_encode(random_bytes(16));
        $data = json_encode(array('token' => $token, 'panel' => '/' . Config::panelPath()), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; script-src 'nonce-" . $nonce . "'; base-uri 'none'; frame-ancestors 'none'");

        echo '<!doctype html><meta charset="utf-8"><title>ezXSS</title>'
            . '<script nonce="' . $nonce . '">var d=' . $data . ';'
            . 'sessionStorage.setItem("ezxss_token",d.token);location.replace(d.panel);</script>';
    }

    /**
     * The OpenID configuration of the issuer, cached for an hour.
     *
     * @return array
     */
    private function discovery()
    {
        $url = $this->provider['issuer'] . '/.well-known/openid-configuration';

        $meta = Cache::remember('oidc:discovery:' . md5($url), function () use ($url) {
            return $this->get($url);
        }, 3600);

        foreach (array('issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri') as $field) {
            if (empty($meta[$field]) || !is_string($meta[$field])) {
                throw new RuntimeException('OpenID configuration is missing ' . $field);
            }
        }
        return $meta;
    }

    /**
     * Find the public key for a kid, refreshing the key set once when it is unknown.
     *
     * @param string $jwksUri
     * @param string $kid
     * @return string PEM
     */
    private function signingKey($jwksUri, $kid)
    {
        $cacheKey = 'oidc:jwks:' . md5($jwksUri);
        foreach (array(false, true) as $refresh) {
            if ($refresh) {
                Cache::forget($cacheKey);
            }
            $jwks = Cache::remember($cacheKey, function () use ($jwksUri) {
                return $this->get($jwksUri);
            }, 3600);

            foreach (isset($jwks['keys']) ? $jwks['keys'] : array() as $jwk) {
                if (isset($jwk['kid'], $jwk['n'], $jwk['e'], $jwk['kty']) && $jwk['kid'] === $kid && $jwk['kty'] === 'RSA') {
                    return $this->rsaPem($this->base64urlDecode($jwk['n']), $this->base64urlDecode($jwk['e']));
                }
            }
        }
        throw new RuntimeException('Unknown id_token signing key');
    }

    /**
     * Build a PEM public key from an RSA modulus and exponent.
     *
     * @param string $n
     * @param string $e
     * @return string
     */
    private function rsaPem($n, $e)
    {
        $int = function ($bytes) {
            $bytes = ltrim($bytes, "\x00");
            if ($bytes === '' || ord($bytes[0]) > 0x7f) {
                $bytes = "\x00" . $bytes;
            }
            return $this->der("\x02", $bytes);
        };

        $rsaKey = $this->der("\x30", $int($n) . $int($e));
        $algorithm = $this->der("\x30", "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00");
        $spki = $this->der("\x30", $algorithm . $this->der("\x03", "\x00" . $rsaKey));

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private function der($tag, $content)
    {
        $len = strlen($content);
        if ($len < 0x80) {
            return $tag . chr($len) . $content;
        }
        $bytes = ltrim(pack('N', $len), "\x00");
        return $tag . chr(0x80 | strlen($bytes)) . $bytes . $content;
    }

    private function get($url)
    {
        return $this->request($url, null);
    }

    private function post($url, $fields)
    {
        return $this->request($url, http_build_query($fields));
    }

    private function request($url, $body)
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => array('Accept: application/json'),
        ));
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);

        $json = is_string($raw) ? json_decode($raw, true) : null;
        if ($status !== 200 || !is_array($json)) {
            throw new RuntimeException('Request to ' . $url . ' failed (' . ($error !== '' ? $error : $status) . ')');
        }
        return $json;
    }

    private function redirectUri()
    {
        $base = (string) Config::get('OIDC_REDIRECT_BASE', '');
        if ($base === '') {
            $base = ($this->isHttps() ? 'https' : 'http') . '://' . HOST;
        }
        return rtrim($base, '/') . $this->path() . '/callback';
    }

    private function path()
    {
        return '/sso/' . $this->provider['id'];
    }

    private function cookieName()
    {
        return 'ezxss_sso_' . $this->provider['id'];
    }

    private function isHttps()
    {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        return Config::get('TRUST_PROXY', false)
            && isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
            && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https';
    }

    private function redirect($url)
    {
        header('Cache-Control: no-store');
        header('Location: ' . $url, true, 302);
    }

    private function stateKey($state)
    {
        return 'oidc:state:' . $this->provider['id'] . ':' . hash('sha256', $state);
    }

    private function base64url($bytes)
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function base64urlDecode($value)
    {
        return (string) base64_decode(strtr((string) $value, '-_', '+/'), true);
    }
}
