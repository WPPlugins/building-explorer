<?php
defined('ABSPATH') || exit;

return array(
    'dependencies' => array('wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-i18n'),
    'version'      => '0.10.0' . '-' . filemtime(__DIR__ . '/editor.js'), // file time: browsers fetch a changed editor.js at once
);
