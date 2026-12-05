<?php

Hook::listen('request.before', function () {
    if (!defined('URI') || explode('/', URI)[0] !== 'api') {
        return;
    }

    $allowed = array('NL', 'BE', 'DE');
    $country = isset($_SERVER['HTTP_CF_IPCOUNTRY']) ? $_SERVER['HTTP_CF_IPCOUNTRY'] : '';
    if (in_array($country, $allowed, true)) {
        return;
    }

    throw new HttpException(403, 'Forbidden');
});
