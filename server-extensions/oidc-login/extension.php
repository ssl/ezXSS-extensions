<?php

require_once __DIR__ . '/OidcLogin.php';

Hook::listen('route.public', function ($first) {
    if ($first !== 'sso' || !preg_match('#^sso/([a-z0-9]+)(/callback)?$#', URI, $m)) {
        return null;
    }

    $provider = OidcLogin::provider($m[1]);
    if ($provider === null || !PublicRouter::panelHostAllowed()) {
        return null;
    }

    $login = new OidcLogin($provider);
    if (isset($m[2])) {
        $login->callback();
    } else {
        $login->start();
    }
    return true;
});

Hook::listen('route.api', function ($uri) {
    $providers = OidcLogin::providers();
    if (!$providers) {
        return null;
    }

    if ($uri === 'api/sso') {
        $list = array();
        foreach ($providers as $provider) {
            $list[] = array('id' => $provider['id'], 'label' => $provider['label']);
        }
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode(array(
            'success' => true,
            'data'    => array('only' => (bool) Config::get('OIDC_ONLY', false), 'providers' => $list),
            'error'   => null,
            'meta'    => (object) array(),
        ));
        return true;
    }

    if (Config::get('OIDC_ONLY', false) && in_array($uri, array('api/auth/login', 'api/auth/twofa', 'api/register'), true)) {
        throw new HttpException(403, 'Password sign-in is disabled');
    }
    return null;
});

Hook::listen('panel.scripts', function ($scripts) {
    $scripts[] = __DIR__ . '/panel.js';
    return $scripts;
});
