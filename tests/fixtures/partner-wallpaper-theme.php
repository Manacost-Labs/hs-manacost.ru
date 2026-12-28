<?php
/** Reproduce the active theme's boxed wallpaper only on the disposable browser-test URL. */
if (!isset($_GET['integration-neverest'])) {
    return;
}

add_filter('body_class', static function ($classes) {
    $classes[] = 'td-boxed-layout';
    return $classes;
});
add_action('wp_head', static function () {
    echo '<style>body {background-image:url("/wp-content/uploads/2026/11/neverest_manacost_wallpaper_2400x1500.png.webp")}'
        // The boxed column comes from the theme options, which the disposable site does not have.
        . '.td-boxed-layout .td-container-wrap{width:1164px;margin-inline:auto}@media (max-width: 1180px){.td-boxed-layout .td-container-wrap{width:100%}}</style>';
});
