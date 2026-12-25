<?php

namespace Bexp\Admin;

defined('ABSPATH') || exit;

/**
 * "Ask AI" box: a ready question to paste into an AI assistant (ChatGPT, Claude, Gemini …) when a step needs help
 * outside the plugin (e.g. the hosting panel, FTP). Looks different from the other hints on purpose (purple, chat icon –
 * chosen by the user).
 *
 * - render($question, $id, $topic, $open, $after): with $topic – a folded one-liner "Ask AI: <topic>" that opens on click
 *   (open right away with $open); without – always open. $after = one line under the button (what to do with the
 *   answer). The question in the language of the admin.
 * - enqueue(): assets/admin/copy.js – the shared "Copy" buttons ([data-bexp-copy-from]).
 * Used in: Import – step 2 (own price list into the import file);
 * Settings › Unit enquiries – own Contact Form 7 form, other form plugins; prices / law, speed-up plugins, color templates
 * (brand colors); First steps (page builders); unit description (MetaBoxes, with the unit's data); video / 360° link.
 */
final class AiHint
{
    /** The shared "Copy" script (footer; safe to call while the page is printed). */
    public static function enqueue(): void
    {
        $js = 'assets/admin/copy.js';
        wp_enqueue_script('bexp-copy', BEXP_URL . $js, array(), (string) filemtime(BEXP_DIR . $js), true);
    }

    /**
     * @param string $question the ready question (plain text)
     * @param string $id       unique id of the question element on the page
     * @param string $topic    short topic, e.g. "How to upload a file via FTP?" – folded box; '' = always open
     * @param bool   $open     a folded box opened right away (e.g. the user is just starting)
     * @param string $after    one line under the button – what to do with the answer ('' = none)
     */
    public static function render(string $question, string $id, string $topic = '', bool $open = false, string $after = ''): void
    {
        self::enqueue();
        $folded = $topic !== '';
        ?>
        <?php if ($folded) : ?>
            <details class="bexp-ai-hint is-folded"<?php echo $open ? ' open' : ''; ?>>
            <summary class="bexp-ai-hint__summary"><span class="bexp-ai-hint__icon dashicons dashicons-format-chat" aria-hidden="true"></span> <span><strong><?php echo esc_html__('Ask AI', 'building-explorer'); ?>:</strong> <?php echo esc_html($topic); ?></span></summary>
        <?php else : ?>
            <div class="bexp-ai-hint">
            <span class="bexp-ai-hint__icon dashicons dashicons-format-chat" aria-hidden="true"></span>
        <?php endif; ?>
            <div class="bexp-ai-hint__body">
                <?php if (!$folded) : ?>
                    <p class="bexp-ai-hint__title"><?php echo esc_html__('Ask AI', 'building-explorer'); ?></p>
                <?php endif; ?>
                <p class="bexp-ai-hint__text"><?php echo esc_html__('Copy this question and paste it into an AI assistant (e.g. ChatGPT, Claude or Gemini) – it will guide you step by step.', 'building-explorer'); ?></p>
                <p class="bexp-ai-hint__question" id="<?php echo esc_attr($id); ?>"><?php echo esc_html($question); ?></p>
                <button type="button" class="button bexp-ai-hint__copy" data-bexp-copy-from="<?php echo esc_attr($id); ?>" data-bexp-copied="<?php echo esc_attr__('Copied', 'building-explorer'); ?>"><?php echo esc_html__('Copy the question', 'building-explorer'); ?></button>
                <?php if ($after !== '') : ?>
                    <p class="bexp-ai-hint__after"><span class="dashicons dashicons-yes" aria-hidden="true"></span><span><strong><?php echo esc_html__('Then:', 'building-explorer'); ?></strong> <?php echo esc_html($after); ?></span></p>
                <?php endif; ?>
            </div>
        <?php echo $folded ? '</details>' : '</div>'; ?>
        <?php
    }
}
