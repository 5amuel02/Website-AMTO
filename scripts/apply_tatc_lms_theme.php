<?php
// Apply the TATC-matched LMS navbar styles stored in public/amto/theme/tatc-boost.scss.
// Run after pulling theme changes:
//   C:\moodle\server\php\php.exe scripts/apply_tatc_lms_theme.php

define('CLI_SCRIPT', true);
require(__DIR__ . '/../config.php');
require_once($CFG->libdir . '/adminlib.php');

$scssfile = __DIR__ . '/../public/amto/theme/tatc-boost.scss';
if (!is_readable($scssfile)) {
    fwrite(STDERR, "File tema tidak ditemukan: {$scssfile}\n");
    exit(1);
}

$scss = (string) file_get_contents($scssfile);
if (strpos($scss, 'tatc-brand-logo') === false) {
    fwrite(STDERR, "File tema tidak berisi gaya navbar TATC.\n");
    exit(1);
}

set_config('scss', $scss, 'theme_boost');
theme_reset_all_caches();
purge_all_caches();

echo "Tema LMS TATC sudah diterapkan dan cache sudah dibersihkan.\n";
