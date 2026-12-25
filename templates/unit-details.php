<?php
/**
 * Unit details – in the modal window and on the unit page.
 *
 * Layout: header (type and location, name, status) → plan + gallery | key figures, price, parameters,
 * accessory units, buttons (enquiry, PDF card, tour) → finish standards (cards) → description.
 *
 * Override in the theme: building-explorer/unit-details.php
 * Variables: $args['unit'] – data from Bexp\UnitData::get(), $args['context'] – 'modal' | 'page'.
 *
 * @package Bexp
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside Templates::render(), variables are local

defined('ABSPATH') || exit;

use Bexp\Frontend\Contact;

$unit    = $args['unit'];
$context = $args['context'] ?? 'page';
$heading = tag_escape($context === 'modal' ? 'h2' : 'h1');
$sub     = tag_escape($context === 'modal' ? 'h3' : 'h2');
$item    = tag_escape($context === 'modal' ? 'h4' : 'h3');

// Key figures – large numbers above the price (empty ones skipped).
$facts = array_filter(array(
    __('Area', 'building-explorer')  => $unit['area'],
    __('Rooms', 'building-explorer') => $unit['rooms'],
    __('Floor', 'building-explorer') => $unit['level'],
), function ($value) {
    return $value !== '';
});

// Sold: the page stays (links from Google, old links), but without the price and the enquiry – information only.
$sold    = $unit['statusKey'] === 'sold';
// Back to the development plan ("Development page" field of the building / estate) – only on the unit page; in the window the plan is underneath.
$back    = $context === 'page' ? (string) ($unit['investmentUrl'] ?? '') : '';
$contact = Contact::button($unit, 'bexp-unit__btn bexp-unit__btn--primary');
$has_content = trim(wp_strip_all_tags($unit['content'])) !== '';
?>
<article class="bexp-unit bexp-unit--<?php echo esc_attr($context); ?>">
    <?php if ($back !== '') : ?>
        <a class="bexp-unit__back" href="<?php echo esc_url($back); ?>"><span aria-hidden="true">←</span> <?php echo esc_html__('Back to the investment', 'building-explorer'); ?></a>
    <?php endif; ?>
    <header class="bexp-unit__header">
        <div class="bexp-unit__heading">
            <p class="bexp-unit__eyebrow">
                <span class="bexp-unit__type"><?php echo esc_html($unit['typeLabel']); ?></span>
                <?php if ($unit['location'] !== '') : ?>
                    <span class="bexp-unit__eyebrow-sep" aria-hidden="true">·</span>
                    <span><?php echo esc_html($unit['location']); ?></span>
                <?php endif; ?>
            </p>
            <<?php echo tag_escape($heading); ?> class="bexp-unit__title"><?php echo esc_html($unit['title']); ?></<?php echo tag_escape($heading); ?>>
        </div>
        <div class="bexp-unit__tools">
            <?php // Promotion badge: next to "Price" in the price box; a unit without a shown price has no box – the badge goes here. ?>
            <?php if (!empty($unit['promo']) && ($sold || $unit['price'] === '')) : ?>
                <span class="bexp-unit__price-promo bexp-unit__promo"><?php echo esc_html($unit['promo']); ?></span>
            <?php endif; ?>
            <span class="bexp-unit__status bexp-unit__status--<?php echo esc_attr($unit['statusKey']); ?>" style="--bexp-status-color: <?php echo esc_attr($unit['status']['color']); ?>">
                <?php echo esc_html($unit['status']['label']); ?>
            </span>
            <?php  ?>
            <?php // "Edit" – only when the logged-in user can edit this unit (get_edit_post_link checks the capability). ?>
            <?php $edit_url = get_edit_post_link($unit['id']); ?>
            <?php if ($edit_url) : ?>
                <a class="bexp-unit__edit" href="<?php echo esc_url($edit_url); ?>"><?php echo esc_html__('Edit', 'building-explorer'); ?></a>
            <?php endif; ?>
        </div>
    </header>

    <?php if ($sold) : ?>
        <div class="bexp-unit__sold" role="note" style="--bexp-status-color: <?php echo esc_attr($unit['status']['color']); ?>">
            <p class="bexp-unit__sold-title"><?php echo esc_html__('This unit has been sold', 'building-explorer'); ?></p>
            <p class="bexp-unit__sold-text"><?php echo esc_html__('Its details are kept for reference. See the other units still available in this investment.', 'building-explorer'); ?></p>
            <?php if ($back !== '') : ?>
                <a class="bexp-unit__sold-link" href="<?php echo esc_url($back); ?>"><?php echo esc_html__('See available units', 'building-explorer'); ?> <span aria-hidden="true">→</span></a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (!empty($unit['owner'])) : ?>
        <p class="bexp-unit__owner">
            <?php echo esc_html__('Accessory unit – sold together with:', 'building-explorer'); ?>
            <?php // data-bexp-unit: in the unit window the link switches the window to that unit (viewer.js), on the unit page – a plain link. ?>
            <a href="<?php echo esc_url($unit['owner']['permalink']); ?>" data-bexp-unit="<?php echo (int) $unit['owner']['id']; ?>"><?php echo esc_html($unit['owner']['title']); ?></a>
        </p>
    <?php endif; ?>

    <div class="bexp-unit__body">
        <?php if ($unit['media']) : ?>
            <?php $first = $unit['media'][0]; ?>
            <?php // Large photo + thumbnails: a thumbnail switches the large photo, a click on the large one – zoom (viewer.js). ?>
            <div class="bexp-unit__media" data-bexp-media>
                <figure class="bexp-unit__stage<?php echo $first['plan'] ? ' is-plan' : ''; ?>">
                    <a class="bexp-unit__stage-link" href="<?php echo esc_url(wp_get_attachment_image_url($first['id'], 'full')); ?>" aria-label="<?php echo esc_attr__('Enlarge the image', 'building-explorer'); ?>">
                        <?php echo wp_kses(wp_get_attachment_image($first['id'], 'large', false, array('sizes' => '(max-width: 782px) 100vw, 640px', 'decoding' => 'async')), \Bexp\Html::allowed()); ?>
                        <span class="bexp-unit__zoom" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="16" height="16"><path d="M10.5 3a7.5 7.5 0 0 1 5.9 12.1l4.8 4.8-1.1 1.1-4.8-4.8A7.5 7.5 0 1 1 10.5 3Zm0 1.5a6 6 0 1 0 0 12 6 6 0 0 0 0-12Zm.75 2.25v3h3v1.5h-3v3h-1.5v-3h-3v-1.5h3v-3h1.5Z" fill="currentColor"/></svg>
                        </span>
                    </a>
                    <figcaption class="bexp-unit__stage-caption"><?php echo esc_html($first['label']); ?></figcaption>
                </figure>
                <?php if (count($unit['media']) > 1) : ?>
                    <ul class="bexp-unit__thumbs" aria-label="<?php echo esc_attr__('Gallery', 'building-explorer'); ?>">
                        <?php foreach ($unit['media'] as $i => $media) : ?>
                            <li>
                                <a class="bexp-unit__thumb<?php echo $media['plan'] ? ' is-plan' : ''; ?>" href="<?php echo esc_url(wp_get_attachment_image_url($media['id'], 'full')); ?>"
                                    data-large="<?php echo esc_url(wp_get_attachment_image_url($media['id'], 'large')); ?>"
                                    data-srcset="<?php echo esc_attr((string) wp_get_attachment_image_srcset($media['id'], 'large')); ?>"
                                    data-label="<?php echo esc_attr($media['label']); ?>"
                                    data-plan="<?php echo $media['plan'] ? '1' : '0'; ?>"
                                    <?php echo $i === 0 ? 'aria-current="true"' : ''; ?>
                                    aria-label="<?php echo esc_attr($media['label'] !== '' ? $media['label'] : sprintf(/* translators: 1: image number, 2: number of images */ __('Image %1$d of %2$d', 'building-explorer'), $i + 1, count($unit['media']))); ?>">
                                    <?php echo wp_kses(wp_get_attachment_image($media['id'], 'thumbnail', false, array('sizes' => '96px', 'loading' => 'lazy')), \Bexp\Html::allowed()); ?>
                                    <?php if ($media['plan']) : ?>
                                        <span class="bexp-unit__thumb-label" aria-hidden="true"><?php echo esc_html($media['label']); ?></span>
                                    <?php endif; ?>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        <?php else : // no photos – a placeholder of the same size (a plain plan icon, no "No image" text for buyers), so the columns do not shift ?>
            <div class="bexp-unit__media">
                <div class="bexp-unit__placeholder">
                    <svg viewBox="0 0 24 24" width="32" height="32" aria-hidden="true"><path d="M4 4h16v16H4zM4 11h6M10 4v3M10 10v4M14 4v6M14 10h6M14 14v6" fill="none" stroke="currentColor" stroke-width="1.25"/></svg>
                </div>
            </div>
        <?php endif; ?>

        <div class="bexp-unit__summary">
            <?php if ($facts) : ?>
                <dl class="bexp-unit__facts">
                    <?php foreach ($facts as $label => $value) : ?>
                        <?php // The storey is a name ("Ground floor") – it may wrap; numbers stay on one line. ?>
                        <div class="bexp-unit__fact<?php echo $label === __('Floor', 'building-explorer') ? ' is-text' : ''; ?>">
                            <dt><?php echo esc_html($label); ?></dt>
                            <dd><?php echo esc_html($value); ?></dd>
                        </div>
                    <?php endforeach; ?>
                </dl>
            <?php endif; ?>

            <?php if (!$sold && $unit['price'] !== '') : ?>
                <?php // Price: "Price" + promotion badge on one line, below it the price (with a promotion the regular one struck through next to it), at the end per m². ?>
                <div class="bexp-unit__price<?php echo !empty($unit['priceOld']) ? ' is-promo' : ''; ?>">
                    <div class="bexp-unit__price-head">
                        <span class="bexp-unit__price-label"><?php echo esc_html__('Price', 'building-explorer'); ?></span>
                        <?php if (!empty($unit['promo'])) : ?>
                            <span class="bexp-unit__price-promo"><?php echo esc_html($unit['promo']); ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="bexp-unit__price-main">
                        <?php // (i) right next to the current price: the lowest price in the 30 days before the reduction (tooltip). ?>
                        <strong class="bexp-unit__price-value"><?php echo esc_html($unit['price']); ?></strong><?php if (!empty($unit['priceLowest'])) : ?><?php echo wp_kses(\Bexp\Frontend\Templates::info(!empty($unit['priceLowestLabel']) ? $unit['priceLowestLabel'] : sprintf(\Bexp\UnitData::lowest_label(true), $unit['priceLowest'])), \Bexp\Html::allowed()); ?><?php endif; ?>
                        <?php if (!empty($unit['priceOld'])) : ?>
                            <s class="bexp-unit__price-old"><?php echo esc_html($unit['priceOld']); ?></s>
                        <?php endif; ?>
                    </div>
                    <?php if ($unit['pricePerM2'] !== '') : ?>
                        <span class="bexp-unit__price-m2"><?php echo esc_html($unit['pricePerM2']); ?> / m²</span>
                    <?php endif; ?>
                    <?php if (!empty($unit['priceHistory'])) : ?>
                        <?php echo wp_kses(\Bexp\Frontend\Templates::history_button((int) $unit['id'], html_entity_decode($unit['title'], ENT_QUOTES, 'UTF-8'), true), \Bexp\Html::allowed()); ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($unit['details']) : ?>
                <dl class="bexp-unit__params">
                    <?php foreach ($unit['details'] as $label => $value) : ?>
                        <div class="bexp-unit__param">
                            <dt><?php echo esc_html($label); ?></dt>
                            <dd><?php echo esc_html($value); ?></dd>
                        </div>
                    <?php endforeach; ?>
                </dl>
            <?php endif; ?>

            <?php if (!empty($unit['package']['items'])) : ?>
                <section class="bexp-unit__package">
                    <<?php echo tag_escape($sub); ?> class="bexp-unit__label"><?php echo esc_html__('Accessory units', 'building-explorer'); ?></<?php echo tag_escape($sub); ?>>
                    <?php // A separate panel (tinted, type as a chip) so it does not read as one more parameter. ?>
                    <dl class="bexp-unit__accs">
                        <?php foreach ($unit['package']['items'] as $acc) : ?>
                            <div class="bexp-unit__acc">
                                <dt>
                                    <span class="bexp-unit__acc-type"><?php echo esc_html($acc['type']); ?></span>
                                    <?php if (!empty($acc['url'])) : ?>
                                        <a href="<?php echo esc_url($acc['url']); ?>" data-bexp-unit="<?php echo (int) $acc['id']; ?>"><?php echo esc_html($acc['title']); ?></a>
                                    <?php else : ?>
                                        <?php echo esc_html($acc['title']); ?>
                                    <?php endif; ?>
                                </dt>
                                <?php if (!$sold) : ?>
                                    <dd><?php echo esc_html($acc['price'] !== '' ? $acc['price'] : '—'); ?></dd>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                        <?php if (!$sold && $unit['package']['total'] !== '') : ?>
                            <div class="bexp-unit__acc bexp-unit__acc--total">
                                <dt><?php echo esc_html_x('Total', 'price of a unit with its accessory units', 'building-explorer'); ?></dt>
                                <dd><?php echo esc_html($unit['package']['total']); ?></dd>
                            </div>
                        <?php endif; ?>
                    </dl>
                </section>
            <?php endif; ?>

            <?php
            // Documents and links: rows with an icon, name and file type on the right.
            $download = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path d="M12 3v11m0 0-4.5-4.5M12 14l4.5-4.5M4.5 15.5v4h15v-4" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>';
            $document = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path d="M6 3h8l4 4v14H6zM14 3v4h4M9 12h6M9 15.5h6M9 19h4" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>';
            $play     = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><circle cx="12" cy="12" r="8.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="m10.25 8.75 5 3.25-5 3.25z" fill="currentColor"/></svg>';
            $docs     = array_filter(array(
                array($unit['pdf'], $download, __('Download unit card', 'building-explorer'), 'PDF'),
                array($unit['prospectus'], $document, __('Information prospectus', 'building-explorer'), 'PDF'),
                array(empty($unit['tour']) ? $unit['video'] : '', $play, __('Video / 360° tour', 'building-explorer'), '↗'), // embedded – separate section below
            ), function ($doc) {
                return $doc[0] !== '';
            });
            ?>
            <?php if ($contact || $docs) : ?>
                <div class="bexp-unit__actions">
                    <?php echo wp_kses($contact, \Bexp\Html::allowed()); ?>
                    <?php if ($docs) : ?>
                        <ul class="bexp-unit__docs">
                            <?php foreach ($docs as $doc) : ?>
                                <li>
                                    <a class="bexp-unit__doc" href="<?php echo esc_url($doc[0]); ?>" target="_blank" rel="noopener">
                                        <span class="bexp-unit__doc-icon"><?php echo wp_kses($doc[1], \Bexp\Html::allowed()); ?></span>
                                        <span class="bexp-unit__doc-label"><?php echo esc_html($doc[2]); ?></span>
                                        <span class="bexp-unit__doc-type" aria-hidden="true"><?php echo esc_html($doc[3]); ?></span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($unit['tour'])) : ?>
        <?php
        $tour      = $unit['tour'];
        $is_video  = $tour['kind'] === 'video';
        $tour_name = $is_video ? __('Video', 'building-explorer') : __('Virtual 360° tour', 'building-explorer');
        // Background before the click: the first photo (not the plan); without photos – a dark box.
        $poster = 0;
        foreach ($unit['media'] as $media) {
            if (!$media['plan']) {
                $poster = $media['id'];
                break;
            }
        }
        ?>
        <section class="bexp-unit__section bexp-unit__tour">
            <div class="bexp-unit__section-head">
                <<?php echo tag_escape($sub); ?> class="bexp-unit__section-title"><?php echo esc_html($tour_name); ?></<?php echo tag_escape($sub); ?>>
                <a class="bexp-unit__section-link" href="<?php echo esc_url($tour['url']); ?>" target="_blank" rel="noopener"><?php echo esc_html__('Open in a new window', 'building-explorer'); ?> <span aria-hidden="true">↗</span></a>
            </div>
            <?php // The frame (iframe) is created only after the click – viewer.js; when the window closes this box comes back (the video stops). ?>
            <div class="bexp-unit__embed" data-bexp-embed="<?php echo esc_url($tour['src']); ?>" data-url="<?php echo esc_url($tour['url']); ?>" data-provider="<?php echo esc_attr($tour['provider']); ?>" data-title="<?php echo esc_attr($tour_name . ' – ' . html_entity_decode($unit['title'], ENT_QUOTES, 'UTF-8')); ?>">
                <button type="button" class="bexp-unit__embed-play<?php echo $poster ? ' has-poster' : ''; ?>">
                    <?php if ($poster) : ?>
                        <?php echo wp_kses(wp_get_attachment_image($poster, 'large', false, array('class' => 'bexp-unit__embed-poster', 'alt' => '', 'loading' => 'lazy', 'sizes' => '(max-width: 782px) 100vw, 1100px')), \Bexp\Html::allowed()); ?>
                    <?php endif; ?>
                    <span class="bexp-unit__embed-cta">
                        <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path d="m8.5 5.5 10 6.5-10 6.5z" fill="currentColor"/></svg>
                        <?php echo esc_html($is_video ? __('Play the video', 'building-explorer') : __('Start the tour', 'building-explorer')); ?>
                    </span>
                    <span class="bexp-unit__embed-note">
                        <?php /* translators: %s: service name, e.g. Matterport */ printf(esc_html__('Content from %s – loads after you click', 'building-explorer'), esc_html($tour['provider'])); ?>
                    </span>
                </button>
            </div>
        </section>
    <?php endif; ?>

    <?php if (!$sold && !empty($unit['standards'])) : ?>
        <section class="bexp-unit__section bexp-unit__standards">
            <div class="bexp-unit__section-head">
                <<?php echo tag_escape($sub); ?> class="bexp-unit__section-title"><?php echo esc_html(count($unit['standards']) === 1 ? __('Finish standard', 'building-explorer') : __('Finish options', 'building-explorer')); ?></<?php echo tag_escape($sub); ?>>
                <?php if ($unit['price'] !== '' && count($unit['standards']) > 1) : ?>
                    <p class="bexp-unit__section-note"><?php echo esc_html__('Prices with finish are estimates – the final cost is agreed individually.', 'building-explorer'); ?></p>
                <?php endif; ?>
            </div>
            <div class="bexp-unit__standards-grid">
                <?php foreach ($unit['standards'] as $standard) : ?>
                    <article class="bexp-unit__standard">
                        <?php if ($standard['image']) : ?>
                            <figure class="bexp-unit__standard-image">
                                <?php echo wp_kses(wp_get_attachment_image($standard['image'], 'medium_large', false, array('sizes' => '(max-width: 782px) 100vw, 480px')), \Bexp\Html::allowed()); ?>
                            </figure>
                        <?php else : ?>
                            <div class="bexp-unit__standard-image bexp-unit__placeholder">
                                <svg viewBox="0 0 24 24" width="32" height="32" aria-hidden="true"><path d="M4 4h16v16H4zM4 11h6M10 4v3M10 10v4M14 4v6M14 10h6M14 14v6" fill="none" stroke="currentColor" stroke-width="1.25"/></svg>
                            </div>
                        <?php endif; ?>
                        <div class="bexp-unit__standard-body">
                            <div class="bexp-unit__standard-head">
                                <<?php echo tag_escape($item); ?> class="bexp-unit__standard-title"><?php echo esc_html($standard['title']); ?></<?php echo tag_escape($item); ?>>
                                <span class="bexp-unit__standard-rate">
                                    <?php echo esc_html($standard['rate'] !== '' ? '+ ' . $standard['rate'] : __('Included in the price', 'building-explorer')); ?>
                                </span>
                            </div>
                            <?php if ($standard['withPrice'] || !empty($standard['included'])) : ?>
                                <p class="bexp-unit__standard-price">
                                    <span><?php echo esc_html__('Estimated price with this finish', 'building-explorer'); ?></span>
                                    <strong><?php echo esc_html($standard['withPrice'] ?: __('Included in the price', 'building-explorer')); ?></strong>
                                </p>
                            <?php endif; ?>
                            <?php if (trim(wp_strip_all_tags($standard['content'])) !== '') : ?>
                                <div class="bexp-unit__standard-text"><?php echo wp_kses_post(wpautop($standard['content'])); ?></div>
                            <?php endif; ?>
                            <?php if ($standard['gallery']) : ?>
                                <ul class="bexp-unit__gallery bexp-unit__gallery--small" aria-label="<?php echo esc_attr(sprintf(/* translators: %s: finish standard name */ __('Gallery: %s', 'building-explorer'), html_entity_decode($standard['title'], ENT_QUOTES, 'UTF-8'))); ?>">
                                    <?php foreach ($standard['gallery'] as $image_id) : ?>
                                        <li>
                                            <a href="<?php echo esc_url(wp_get_attachment_image_url($image_id, 'full')); ?>" target="_blank" rel="noopener">
                                                <?php echo wp_kses(wp_get_attachment_image($image_id, 'thumbnail', false, array('sizes' => '80px')), \Bexp\Html::allowed()); ?>
                                            </a>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <?php // PDF – download button, description page – link button; both set – both buttons. ?>
                            <?php if ($standard['pdf'] || !empty($standard['page'])) : ?>
                                <div class="bexp-unit__standard-links">
                                    <?php if ($standard['pdf']) : ?>
                                        <a class="bexp-unit__standard-btn" href="<?php echo esc_url($standard['pdf']); ?>" target="_blank" rel="noopener">
                                            <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="M12 3v11m0 0-4.5-4.5M12 14l4.5-4.5M4.5 15.5v4h15v-4" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>
                                            <?php echo esc_html__('Download specification (PDF)', 'building-explorer'); ?>
                                        </a>
                                    <?php endif; ?>
                                    <?php if (!empty($standard['page'])) : ?>
                                        <a class="bexp-unit__standard-btn" href="<?php echo esc_url($standard['page']); ?>">
                                            <?php echo esc_html__('See details', 'building-explorer'); ?>
                                            <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="M5 12h13m0 0-5-5m5 5-5 5" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($has_content) : ?>
        <section class="bexp-unit__section bexp-unit__description">
            <<?php echo tag_escape($sub); ?> class="bexp-unit__section-title"><?php echo esc_html__('Description', 'building-explorer'); ?></<?php echo tag_escape($sub); ?>>
            <div class="bexp-unit__content"><?php echo wp_kses_post(wpautop($unit['content'])); ?></div>
        </section>
    <?php endif; ?>

    <?php if (!$sold && !empty($unit['sellers'])) : ?>
        <section class="bexp-unit__section bexp-unit__sellers">
            <<?php echo tag_escape($sub); ?> class="bexp-unit__section-title"><?php echo esc_html(count($unit['sellers']) === 1 ? __('Your contact person', 'building-explorer') : __('Your contact people', 'building-explorer')); ?></<?php echo tag_escape($sub); ?>>
            <div class="bexp-unit__sellers-grid">
                <?php foreach ($unit['sellers'] as $seller) : ?>
                    <article class="bexp-unit__seller">
                        <?php if ($seller['photo']) : ?>
                            <figure class="bexp-unit__seller-photo"><?php echo wp_kses(wp_get_attachment_image($seller['photo'], 'medium', false, array('sizes' => '96px', 'alt' => '')), \Bexp\Html::allowed()); ?></figure>
                        <?php else : ?>
                            <div class="bexp-unit__seller-photo bexp-unit__placeholder" aria-hidden="true"><svg viewBox="0 0 24 24" width="28" height="28"><path d="M12 12.25a3.75 3.75 0 1 0 0-7.5 3.75 3.75 0 0 0 0 7.5zM4.75 19.25c.6-3.2 3.3-5 7.25-5s6.65 1.8 7.25 5" fill="none" stroke="currentColor" stroke-width="1.25"/></svg></div>
                        <?php endif; ?>
                        <div class="bexp-unit__seller-body">
                            <<?php echo tag_escape($item); ?> class="bexp-unit__seller-name"><?php echo esc_html($seller['name']); ?></<?php echo tag_escape($item); ?>>
                            <?php if ($seller['position'] !== '') : ?><p class="bexp-unit__seller-position"><?php echo esc_html($seller['position']); ?></p><?php endif; ?>
                            <ul class="bexp-unit__seller-contact">
                                <?php if ($seller['phone'] !== '') : ?><li><a href="<?php echo esc_url($seller['phoneHref']); ?>"><svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="M6.5 3.75h3l1.5 4-2 1.25a11 11 0 0 0 5 5l1.25-2 4 1.5v3a2 2 0 0 1-2.25 2A15.5 15.5 0 0 1 4.5 6a2 2 0 0 1 2-2.25z" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/></svg><span><?php echo esc_html($seller['phone']); ?></span></a></li><?php endif; ?>
                                <?php if ($seller['email'] !== '') : ?><li><a href="mailto:<?php echo esc_attr($seller['email']); ?>"><svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="M3.75 6.75h16.5v10.5H3.75zM4 7l8 6 8-6" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/></svg><span><?php echo esc_html($seller['email']); ?></span></a></li><?php endif; ?>
                                <?php if ($seller['whatsapp'] !== '') : ?><li><a href="<?php echo esc_url($seller['whatsapp']); ?>" target="_blank" rel="noopener"><svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="M4 20l1.3-4.2A8 8 0 1 1 8.3 18.8z" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/></svg><span>WhatsApp</span></a></li><?php endif; ?>
                            </ul>
                            <?php if ($seller['hours'] !== '' || $seller['languages'] !== '') : ?>
                                <p class="bexp-unit__seller-meta"><?php echo esc_html(implode(' · ', array_filter(array($seller['hours'], $seller['languages'])))); ?></p>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($context === 'modal') : ?>
        <footer class="bexp-unit__footer">
            <a class="bexp-unit__more" href="<?php echo esc_url($unit['permalink']); ?>"><?php echo esc_html__('Open the unit page', 'building-explorer'); ?> <span aria-hidden="true">→</span></a>
        </footer>
    <?php endif; ?>
</article>
