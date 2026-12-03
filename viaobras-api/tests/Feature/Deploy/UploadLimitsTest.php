<?php

it('lets the production PHP receive the largest document the app accepts', function () {
    $ini = parse_ini_file(base_path('docker/php/uploads.ini'));
    $kilobytes = fn (string $value) => ini_parse_quantity($value) / 1024;

    expect($kilobytes($ini['upload_max_filesize']))->toBeGreaterThan(config('viaobras.documents.max_kb'))
        ->and($kilobytes($ini['post_max_size']))->toBeGreaterThan($kilobytes($ini['upload_max_filesize']));
});
