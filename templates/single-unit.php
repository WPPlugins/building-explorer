<?php
/**
 * Unit page.
 *
 * Override in the theme: building-explorer/single-unit.php (or the standard single-bexp_unit.php; in a block theme
 * also the block template "single-bexp_unit").
 *
 * Classic theme: get_header() / get_footer(). Block theme (Twenty Twenty-Five etc.): it has no header.php / footer.php –
 * get_header() fell back to an old built-in header (no menu of the theme, "Proudly powered by WordPress"), so the page
 * is built like the theme's own templates: its "header" and "footer" template parts around the unit.
 *
 * @package Bexp
 */

defined('ABSPATH') || exit;

use Bexp\Frontend\Templates;
use Bexp\Frontend\Viewer;
use Bexp\UnitData;

Viewer::enqueue();

// The unit, printed in place (unit-details.php escapes everything it prints).
$bexp_unit_main = static function () {
    echo '<main class="bexp-single">';
    while (have_posts()) {
        the_post();
        Templates::output('unit-details.php', array('unit' => UnitData::get(get_the_ID()), 'context' => 'page'));
    }
    echo '</main>';
    rewind_posts(); // the theme footer may read the query again
};

if (!wp_is_block_theme()) {
    get_header();
    $bexp_unit_main();
    get_footer();
    return;
}

// Block theme: the header and footer parts are rendered once before wp_head() only to enqueue the styles of their
// blocks (so they are printed in <head>); the output of this pass is dropped, the parts print themselves below.
ob_start();
block_template_part('header');
block_template_part('footer');
ob_end_clean();
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<div class="wp-site-blocks">
    <?php
    block_template_part('header');
    $bexp_unit_main();
    block_template_part('footer');
    ?>
</div>
<?php wp_footer(); ?>
</body>
</html>
