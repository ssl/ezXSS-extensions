<?php

Hook::listen('auth.username_rule', function ($rule) {
    $rule['label'] = 'Email';
    $rule['type'] = 'email';
    $rule['hint'] = 'Up to 60 characters. You log in with this address.';
    $rule['pattern'] = '^[^\s@]+@[^\s@]+\.[^\s@]+$';
    $rule['message'] = 'Enter a valid email address.';

    return $rule;
});
