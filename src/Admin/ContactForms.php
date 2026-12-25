<?php

namespace Bexp\Admin;

use Bexp\Frontend\Contact;
use Bexp\Settings as Options;

defined('ABSPATH') || exit;

/**
 * Enquiry form – help with Contact Form 7 (Settings › General › Unit enquiries):
 * list of CF7 forms, check of the chosen one (bexp-unit field in the form, [bexp-unit] in the mail),
 * ready templates to copy and "Create the form for me" (admin_post_bexp_create_cf7).
 * Other form plugins: the field is filled by name or by the CSS class bexp-unit (viewer.js) – here only instructions.
 */
final class ContactForms
{
    const ACTION = 'bexp_create_cf7';

    public function hooks(): void
    {
        add_action('admin_post_' . self::ACTION, array($this, 'create'));
    }

    public static function cf7_active(): bool
    {
        return class_exists('WPCF7_ContactForm') && function_exists('wpcf7_contact_form');
    }

    /** Whether the current user can create a CF7 form and save it in the settings. */
    public static function can_create(): bool
    {
        return self::cf7_active() && current_user_can('manage_options') && current_user_can('wpcf7_edit_contact_forms');
    }

    public static function create_url(): string
    {
        return wp_nonce_url(admin_url('admin-post.php?action=' . self::ACTION), self::ACTION);
    }

    /**
     * CF7 forms: [shortcode => ['title' => …, 'ok' => whether it has the bexp-unit field]].
     */
    public static function cf7_forms(): array
    {
        if (!self::cf7_active()) {
            return array();
        }
        $forms = array();
        foreach (\WPCF7_ContactForm::find(array('orderby' => 'title', 'order' => 'ASC')) as $form) {
            $forms[$form->shortcode()] = array(
                'title' => $form->title(),
                'ok'    => self::has_field($form),
            );
        }
        return $forms;
    }

    /**
     * CF7 form from a shortcode ([contact-form-7 id="hash|ID" …]) or null (another shortcode / does not exist).
     */
    public static function cf7_form(string $shortcode)
    {
        if (!self::cf7_active() || !preg_match('/^\[(contact-form-7|contact-form)\s+([^\]]*)\]$/', trim($shortcode), $m)) {
            return null;
        }
        $atts = shortcode_parse_atts($m[2]);
        $id   = is_array($atts) ? trim((string) ($atts['id'] ?? '')) : '';
        if ($id === '') {
            return null;
        }
        $form = function_exists('wpcf7_get_contact_form_by_hash') ? wpcf7_get_contact_form_by_hash($id) : null;
        if (!$form && ctype_digit($id)) {
            $form = wpcf7_contact_form((int) $id);
        }
        return $form ?: null;
    }

    private static function has_field($form): bool
    {
        return (bool) $form->scan_form_tags(array('name' => Contact::FIELD));
    }

    /**
     * Notes on the saved CF7 form: ['missing' | 'no_field' | 'no_mail_tag' => true]. Empty = fine or not CF7.
     */
    public static function issues(string $shortcode): array
    {
        if (!self::cf7_active() || !preg_match('/^\[(contact-form-7|contact-form)\b/', trim($shortcode))) {
            return array();
        }
        $form = self::cf7_form($shortcode);
        if (!$form) {
            return array('missing' => true);
        }
        $issues = array();
        if (!self::has_field($form)) {
            $issues['no_field'] = true;
        }
        $mail = (array) $form->prop('mail');
        if (strpos((string) ($mail['body'] ?? '') . (string) ($mail['subject'] ?? ''), '[' . Contact::FIELD . ']') === false) {
            $issues['no_mail_tag'] = true;
        }
        return $issues;
    }

    public static function edit_url(string $shortcode): string
    {
        $form = self::cf7_form($shortcode);
        return $form ? admin_url('admin.php?page=wpcf7&post=' . (int) $form->id() . '&action=edit') : '';
    }

    /** Ready CF7 form content (labels around the fields – matches the enquiry window styles). */
    public static function form_template(): string
    {
        return implode("\n\n", array(
            '<label>' . __('Full name', 'building-explorer') . "\n[text* your-name autocomplete:name]</label>",
            '<label>' . __('Email', 'building-explorer') . "\n[email* your-email autocomplete:email]</label>",
            '<label>' . __('Phone', 'building-explorer') . "\n[tel your-phone autocomplete:tel]</label>",
            '<label>' . _x('Message', 'enquiry form field', 'building-explorer') . "\n[textarea your-message placeholder \"" . __('Hello, please contact me about this unit.', 'building-explorer') . "\"]</label>",
            '[acceptance consent] ' . __('I agree to be contacted about my enquiry.', 'building-explorer') . ' [/acceptance]',
            '[hidden ' . Contact::FIELD . ']',
            '[submit "' . __('Send enquiry', 'building-explorer') . '"]',
        ));
    }

    /** Subject of the mail to the sales team. */
    public static function mail_subject(): string
    {
        /* translators: [_site_title] and [your-name] are Contact Form 7 mail tags – keep them as they are */
        return __('Unit enquiry from [_site_title] – [your-name]', 'building-explorer');
    }

    /** Body of the mail to the sales team – with [bexp-unit] (name, location, price and URL of the unit). */
    public static function mail_template(): string
    {
        return implode("\n", array(
            /* translators: [_site_title] is a Contact Form 7 mail tag – keep it as it is */
            __('Unit enquiry from [_site_title]', 'building-explorer'),
            '',
            '[' . Contact::FIELD . ']',
            '',
            __('From:', 'building-explorer') . ' [your-name] <[your-email]>',
            __('Phone:', 'building-explorer') . ' [your-phone]',
            '',
            __('Message:', 'building-explorer'),
            '[your-message]',
            '',
            '-- ',
            __('Sent from the unit enquiry form (Building Explorer)', 'building-explorer'),
        ));
    }

    /**
     * "Create the form for me": a new CF7 form from the templates, set right away as the enquiry form.
     */
    public function create(): void
    {
        check_admin_referer(self::ACTION);
        if (!self::can_create()) {
            wp_die(esc_html__('You are not allowed to do this.', 'building-explorer'), 403);
        }

        $form = \WPCF7_ContactForm::get_template(array('title' => __('Building Explorer – unit enquiry', 'building-explorer')));
        $mail = (array) $form->prop('mail');
        $mail['subject'] = self::mail_subject();
        $mail['body']    = self::mail_template();
        $form->set_properties(array(
            'form' => self::form_template(),
            'mail' => $mail,
        ));
        $id = $form->save();

        $status = 'error';
        if ($id) {
            $created  = wpcf7_contact_form((int) $id);
            $settings = get_option(Options::OPTION, array());
            $settings = is_array($settings) ? $settings : array();
            $settings['contact_shortcode'] = $created ? $created->shortcode() : '';
            // We change one field of the saved settings – without the settings form's sanitize() (it expects fields from all tabs).
            remove_all_filters('sanitize_option_' . Options::OPTION);
            update_option(Options::OPTION, $settings);
            $status = $created ? 'created' : 'error';
        }

        wp_safe_redirect(add_query_arg(array('page' => Settings::PAGE, 'tab' => 'general', 'bexp_cf7' => $status), admin_url('admin.php')) . '#bexp-contact-shortcode');
        exit;
    }
}
