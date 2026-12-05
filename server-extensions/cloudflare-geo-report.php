<?php

Hook::listen('report.before_store', function ($data) {
    $country = isset($_SERVER['HTTP_CF_IPCOUNTRY']) ? $_SERVER['HTTP_CF_IPCOUNTRY'] : '';
    if ($country === '' || $country === 'XX') {
        return $data;
    }

    $extra = json_decode((string) $data->extra, true);
    if (!is_array($extra)) {
        $extra = $data->extra === '' ? array() : array('value' => $data->extra);
    }
    $extra['cf_country'] = $country;
    $data->extra = json_encode($extra);

    return $data;
});
