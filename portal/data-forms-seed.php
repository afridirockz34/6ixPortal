<?php
/**
 * 6ix Portal — Forms system: one-time seed.
 *
 * Creates the real forms from the original 6ixdevelopers.com — verified
 * this session field-by-field against the live site's actual HTML — as
 * six_form posts, so the site has working forms the moment this code goes
 * live with no admin setup required. Idempotent (checked by key) and
 * guarded by its own option, matching marketing/setup.php's pattern.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function six_forms_seed_defaults() {
	return array(
		// ── 1. Google Ads $1800 credit eligibility — 3 steps ────────────
		array(
			'key'          => 'eligibility',
			'title'        => 'Google Ads $1800 Credit Eligibility',
			'heading'      => 'Check Your Eligibility To Get Up To $1800 In Google Ads Credit',
			'sub'          => 'Fill out the form below to apply the offer to your account.',
			'submit_label' => 'Check Eligibility',
			'fields'       => array(
				array( 'key' => 'company1', 'type' => 'text', 'label' => 'Business name', 'required' => true, 'placeholder' => '', 'step' => 1, 'options' => array() ),
				array( 'key' => 'inquiry-typed', 'type' => 'select', 'label' => 'Choose a sign-up offer', 'required' => true, 'placeholder' => '', 'step' => 1, 'options' => array(
					'$600 in ad credit (Spend $600 with Google Ads in the first 60 days to unlock the credit)',
					'$1200 in ad credit (Spend $1800 with Google Ads in the first 60 days to unlock the credit)',
					'$1800 in ad credit (Spend $3600 with Google Ads in the first 60 days to unlock the credit)',
				) ),
				array( 'key' => 'account-type', 'type' => 'select', 'label' => 'Do you already have a Google Ads account?', 'required' => true, 'placeholder' => '', 'step' => 1, 'options' => array( 'Yes', 'No' ) ),
				array( 'key' => 'website1', 'type' => 'text', 'label' => 'Provide website URL', 'required' => true, 'placeholder' => 'https://', 'step' => 2, 'options' => array() ),
				array( 'key' => 'email1', 'type' => 'email', 'label' => 'Email address', 'required' => true, 'placeholder' => '', 'step' => 2, 'options' => array() ),
				array( 'key' => 'username1', 'type' => 'text', 'label' => 'Full name', 'required' => true, 'placeholder' => 'Name', 'step' => 3, 'options' => array() ),
				array( 'key' => 'phone1', 'type' => 'tel', 'label' => 'Phone number', 'required' => false, 'placeholder' => 'Phone', 'step' => 3, 'options' => array() ),
			),
			'owner_subject' => 'New {form_title} submission',
		),

		// ── 2. Google Ads audit request — 8 steps ───────────────────────
		array(
			'key'          => 'audit',
			'title'        => 'Google Ads Audit Request',
			'heading'      => 'Google Ads Audit Request',
			'sub'          => 'Tell us about your account and our certified specialists will audit it for you.',
			'submit_label' => 'SEND MESSAGE',
			'fields'       => array(
				array( 'key' => 'audit-inquiry-type', 'type' => 'select', 'label' => 'Are you requesting an account audit for your business or someone else?', 'required' => true, 'placeholder' => '', 'step' => 1, 'options' => array( 'My Business', "Someone Else's Business" ) ),
				array( 'key' => 'aboutbusiness', 'type' => 'text', 'label' => 'Tell us about your Business / Industry', 'required' => true, 'placeholder' => '', 'step' => 1, 'options' => array() ),
				array( 'key' => 'audit-company-name', 'type' => 'text', 'label' => 'Business name', 'required' => true, 'placeholder' => '', 'step' => 2, 'options' => array() ),
				array( 'key' => 'audit-website', 'type' => 'text', 'label' => 'Provide website URL', 'required' => true, 'placeholder' => 'https://', 'step' => 2, 'options' => array() ),
				array( 'key' => 'audit-goals', 'type' => 'text', 'label' => 'Google Ads Marketing Objective', 'required' => true, 'placeholder' => 'E.g. 30 leads/month', 'step' => 3, 'options' => array() ),
				array( 'key' => 'audit-services', 'type' => 'text', 'label' => 'Description of services / products', 'required' => false, 'placeholder' => '', 'step' => 3, 'options' => array() ),
				array( 'key' => 'audit-comp', 'type' => 'text', 'label' => 'Your top online competitors', 'required' => false, 'placeholder' => '', 'step' => 4, 'options' => array() ),
				array( 'key' => 'audit-selling', 'type' => 'text', 'label' => 'Your Unique Selling Proposition', 'required' => false, 'placeholder' => '', 'step' => 4, 'options' => array() ),
				array( 'key' => 'audit-current-leads', 'type' => 'number', 'label' => 'Current number of leads / month', 'required' => false, 'placeholder' => '', 'step' => 5, 'options' => array() ),
				array( 'key' => 'audit-desired-leads', 'type' => 'number', 'label' => 'Desired number of leads / month', 'required' => false, 'placeholder' => '', 'step' => 5, 'options' => array() ),
				array( 'key' => 'audit-monthly-ads', 'type' => 'number', 'label' => 'Your current monthly ad spend', 'required' => true, 'placeholder' => '', 'step' => 6, 'options' => array() ),
				array( 'key' => 'audit-account', 'type' => 'text', 'label' => 'Google Ads account ID', 'required' => false, 'placeholder' => 'We will not send an access request without your permission', 'step' => 6, 'options' => array() ),
				array( 'key' => 'audit-username', 'type' => 'text', 'label' => 'Full name', 'required' => true, 'placeholder' => 'Name', 'step' => 7, 'options' => array() ),
				array( 'key' => 'audit-email', 'type' => 'email', 'label' => 'Email address', 'required' => true, 'placeholder' => 'Email', 'step' => 7, 'options' => array() ),
				array( 'key' => 'audit-phone', 'type' => 'tel', 'label' => 'Phone number', 'required' => false, 'placeholder' => 'Phone', 'step' => 8, 'options' => array() ),
			),
			'owner_subject' => 'New {form_title} submission',
		),

		// ── 3. Website Design — Get Quote Now (flat, single page) ──────
		array(
			'key'          => 'quote-website-design',
			'title'        => 'Get Quote Now — Website Design',
			'heading'      => 'Get Quote Now',
			'sub'          => "Tell us about your website project and we'll send you a quote within one business day.",
			'submit_label' => 'SEND MESSAGE',
			'fields'       => array(
				array( 'key' => 'username', 'type' => 'text', 'label' => 'Full name', 'required' => false, 'placeholder' => 'Name', 'step' => 1, 'options' => array() ),
				array( 'key' => 'email', 'type' => 'email', 'label' => 'Email address', 'required' => false, 'placeholder' => 'Email', 'step' => 1, 'options' => array() ),
				array( 'key' => 'phone', 'type' => 'tel', 'label' => 'Phone number', 'required' => false, 'placeholder' => 'Phone', 'step' => 1, 'options' => array() ),
				array( 'key' => 'website', 'type' => 'text', 'label' => 'Provide website URL', 'required' => false, 'placeholder' => 'Current Website', 'step' => 1, 'options' => array() ),
				array( 'key' => 'package', 'type' => 'select_placeholder', 'label' => 'Website Type', 'required' => false, 'placeholder' => 'Website Type', 'step' => 1, 'options' => array(
					'Starter (1 to 5 Pages)', 'Standard (6 to 12 Pages)', 'Advanced / E-Commerce (13+ Pages)',
				) ),
				array( 'key' => 'textarea', 'type' => 'textarea', 'label' => 'Additional information', 'required' => false, 'placeholder' => 'Message', 'step' => 1, 'options' => array() ),
				array( 'key' => 'claim-google-ads', 'type' => 'checkbox', 'label' => 'Claim Free Google Ads Setup Valued $1500', 'required' => false, 'placeholder' => '', 'step' => 1, 'options' => array() ),
			),
			'owner_subject' => 'New {form_title} submission',
		),

		// ── 4. SEO — Schedule SEO Call Today (flat, single page) ───────
		array(
			'key'          => 'quote-seo',
			'title'        => 'Schedule SEO Call Today',
			'heading'      => 'Schedule SEO Call Today',
			'sub'          => 'Book a call with our SEO team and start seeing results in 30 days.',
			'submit_label' => 'SEND MESSAGE',
			'fields'       => array(
				array( 'key' => 'username', 'type' => 'text', 'label' => 'Full name', 'required' => false, 'placeholder' => 'Name', 'step' => 1, 'options' => array() ),
				array( 'key' => 'email', 'type' => 'email', 'label' => 'Email address', 'required' => false, 'placeholder' => 'Email', 'step' => 1, 'options' => array() ),
				array( 'key' => 'phone', 'type' => 'tel', 'label' => 'Phone number', 'required' => false, 'placeholder' => 'Phone', 'step' => 1, 'options' => array() ),
				array( 'key' => 'company', 'type' => 'text', 'label' => 'Business name', 'required' => false, 'placeholder' => 'Company', 'step' => 1, 'options' => array() ),
				array( 'key' => 'website', 'type' => 'text', 'label' => 'Provide website URL', 'required' => false, 'placeholder' => 'Current Website', 'step' => 1, 'options' => array() ),
				array( 'key' => 'keywords', 'type' => 'text', 'label' => 'Keywords', 'required' => false, 'placeholder' => 'Enter keywords separated by comma', 'step' => 1, 'options' => array() ),
				array( 'key' => 'textarea', 'type' => 'textarea', 'label' => 'Additional information', 'required' => false, 'placeholder' => 'Message', 'step' => 1, 'options' => array() ),
			),
			'owner_subject' => 'New {form_title} submission',
		),

		// ── 5. Social Media — Get Quote Now (flat, single page) ────────
		array(
			'key'          => 'quote-social-media',
			'title'        => 'Get Quote Now — Social Media',
			'heading'      => 'Get Quote Now',
			'sub'          => 'Tell us about your brand and our social media team will put a plan together for you.',
			'submit_label' => 'SEND MESSAGE',
			'fields'       => array(
				array( 'key' => 'username', 'type' => 'text', 'label' => 'Full name', 'required' => false, 'placeholder' => 'Name', 'step' => 1, 'options' => array() ),
				array( 'key' => 'email', 'type' => 'email', 'label' => 'Email address', 'required' => false, 'placeholder' => 'Email', 'step' => 1, 'options' => array() ),
				array( 'key' => 'phone', 'type' => 'tel', 'label' => 'Phone number', 'required' => false, 'placeholder' => 'Phone', 'step' => 1, 'options' => array() ),
				array( 'key' => 'company', 'type' => 'text', 'label' => 'Business name', 'required' => false, 'placeholder' => 'Company', 'step' => 1, 'options' => array() ),
				array( 'key' => 'website', 'type' => 'text', 'label' => 'Provide website URL', 'required' => false, 'placeholder' => 'Current Website', 'step' => 1, 'options' => array() ),
				array( 'key' => 'chk', 'type' => 'checkbox_group', 'label' => 'Social Media Inquiry', 'required' => false, 'placeholder' => '', 'step' => 1, 'options' => array(
					'Social Media Management', 'Social Media Paid Advertising', 'Social Media Organic Engagement', 'Social Media Brand Awareness',
				) ),
				array( 'key' => 'textarea', 'type' => 'textarea', 'label' => 'Additional information', 'required' => false, 'placeholder' => 'Message', 'step' => 1, 'options' => array() ),
			),
			'owner_subject' => 'New {form_title} submission',
		),

		// ── 6. Google Ads — Book Your Consultation — 4 steps ────────────
		// No live version of this one exists on the original site anymore
		// (its markup is dead/commented-out there), but it's real code that
		// was once live, so it keeps the same 4-step shape.
		array(
			'key'          => 'consultation-form',
			'title'        => 'Book Your Google Ads Consultation',
			'heading'      => 'Book Your Google Ads Consultation',
			'sub'          => 'Tell us about your business and a Google Ads specialist will reach out to you.',
			'submit_label' => 'Book My Consultation',
			'fields'       => array(
				array( 'key' => 'inquiry-type', 'type' => 'select', 'label' => 'Google Ads Marketing Objective', 'required' => true, 'placeholder' => '', 'step' => 1, 'options' => array(
					'More qualified leads', 'More phone calls', 'More sales / bookings', 'More website traffic', 'Not sure yet',
				) ),
				array( 'key' => 'website', 'type' => 'text', 'label' => 'Provide website URL', 'required' => false, 'placeholder' => 'Current website', 'step' => 1, 'options' => array() ),
				array( 'key' => 'company', 'type' => 'text', 'label' => 'Business name', 'required' => true, 'placeholder' => '', 'step' => 2, 'options' => array() ),
				array( 'key' => 'username', 'type' => 'text', 'label' => 'Full name', 'required' => true, 'placeholder' => '', 'step' => 2, 'options' => array() ),
				array( 'key' => 'email', 'type' => 'email', 'label' => 'Email address', 'required' => true, 'placeholder' => '', 'step' => 3, 'options' => array() ),
				array( 'key' => 'phone', 'type' => 'tel', 'label' => 'Phone number', 'required' => false, 'placeholder' => '', 'step' => 3, 'options' => array() ),
				array( 'key' => 'textarea', 'type' => 'textarea', 'label' => 'Additional information', 'required' => false, 'placeholder' => 'Message', 'step' => 4, 'options' => array() ),
			),
			'owner_subject' => 'New {form_title} submission',
		),

		// ── 7. Contact — Book a Call (flat, single page) ───────────────
		array(
			'key'          => 'contact',
			'title'        => 'Contact Form — Book a Call',
			'heading'      => 'Book a Call',
			'sub'          => '',
			'submit_label' => 'SEND MESSAGE',
			'fields'       => array(
				array( 'key' => 'username', 'type' => 'text', 'label' => 'Full name', 'required' => false, 'placeholder' => 'Name', 'step' => 1, 'options' => array() ),
				array( 'key' => 'email', 'type' => 'email', 'label' => 'Email address', 'required' => false, 'placeholder' => 'Email', 'step' => 1, 'options' => array() ),
				array( 'key' => 'phone', 'type' => 'tel', 'label' => 'Phone number', 'required' => false, 'placeholder' => 'Phone', 'step' => 1, 'options' => array() ),
				array( 'key' => 'company', 'type' => 'text', 'label' => 'Business name', 'required' => false, 'placeholder' => 'Company', 'step' => 1, 'options' => array() ),
				array( 'key' => 'website', 'type' => 'text', 'label' => 'Provide website URL', 'required' => false, 'placeholder' => 'Current Website', 'step' => 1, 'options' => array() ),
				array( 'key' => 'textarea', 'type' => 'textarea', 'label' => 'How can we help?', 'required' => false, 'placeholder' => 'Message', 'step' => 1, 'options' => array() ),
			),
			'owner_subject' => 'New {form_title} submission',
		),
	);
}

add_action( 'wp_loaded', function () {
	if ( get_option( 'six_forms_seeded_v1' ) ) return;
	update_option( 'six_forms_seeded_v1', 1 );

	foreach ( six_forms_seed_defaults() as $f ) {
		// Already seeded? (defensive extra check on top of the option guard above)
		if ( get_posts( array( 'post_type' => 'six_form', 'meta_key' => 'six_form_key', 'meta_value' => $f['key'], 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids' ) ) ) continue;

		$post_id = wp_insert_post( array(
			'post_title'  => $f['title'],
			'post_type'   => 'six_form',
			'post_status' => 'publish',
			'post_name'   => $f['key'],
		) );
		if ( ! $post_id || is_wp_error( $post_id ) ) continue;

		update_post_meta( $post_id, 'six_form_key', $f['key'] );
		update_post_meta( $post_id, 'six_form_heading', $f['heading'] );
		update_post_meta( $post_id, 'six_form_sub', $f['sub'] );
		update_post_meta( $post_id, 'six_form_submit_label', $f['submit_label'] );
		update_post_meta( $post_id, 'six_form_fields_json', wp_json_encode( $f['fields'] ) );
		update_post_meta( $post_id, 'six_form_owner_subject', $f['owner_subject'] );
		// One intro sentence — the submitted fields render as their own clean
		// table below it (see six_forms_handle_submit()), so the body itself
		// stays a short line rather than duplicating {all_fields} as text.
		update_post_meta( $post_id, 'six_form_owner_body', 'A new {form_title} submission was just received on the website — see the details below.' );
		update_post_meta( $post_id, 'six_form_customer_enabled', 0 );
		update_post_meta( $post_id, 'six_form_customer_subject', 'Thanks for reaching out!' );
		update_post_meta( $post_id, 'six_form_customer_body', "Thanks — we've received your submission and will be in touch shortly.\n\nThe 6ix Developers team" );
	}
}, 20 );

/**
 * System-generated notification templates — NOT visitor-facing forms (no
 * shortcode, no fields, never rendered by six_forms_render()). Reuses the
 * exact same six_form post type + Emails meta box as the 7 real lead forms
 * above, purely so every email template in the system — form or event —
 * lives in one editable list with one familiar editor, per the "under all
 * forms admin dashboard have all the forms for system forms/notifications"
 * request. Distinguished by six_form_is_system=1 (checked by
 * class-forms-admin.php to hide the irrelevant Fields/Settings UI and by
 * the "Type" admin-list column).
 *
 * Sent via six_send_system_email() in class-system-emails.php, which merge-
 * tags {snake_case_key} placeholders the same way form submissions do —
 * see each event's call site (class-odoo.php, ajax-onboarding.php,
 * ajax-handlers.php) for exactly which merge keys it passes.
 */
function six_system_email_seed_defaults() {
	return array(
		array(
			'key'             => 'onboarding_abandoned',
			'title'           => 'System: Onboarding Abandoned',
			'owner_subject'   => 'Onboarding Abandoned — {client_name} (stopped at {stopped_at_step})',
			'owner_body'      => "{client_name} started onboarding but didn't finish.\n\n{all_fields}\n\nOur automated nurture email and SMS have already gone out — this is for visibility. Reach out personally if this looks like a high-value lead.",
			'customer_enabled'=> 0, // The existing automated nurture email/SMS already covers the customer for this event — this template is admin-only unless enabled.
			'customer_subject'=> "Let's finish setting up your account",
			'customer_body'   => "Hi {client_name},\n\nWe noticed you didn't finish onboarding with 6ix Developers. Pick up right where you left off whenever you're ready — it only takes a couple of minutes.\n\nQuestions in the meantime? Just reply to this email.\n\nThe 6ix Developers team",
		),
		array(
			'key'             => 'onboarding_completed',
			'title'           => 'System: Onboarding Completed',
			'owner_subject'   => 'Onboarding Completed — {client_name}',
			'owner_body'      => "{client_name} finished onboarding and is now a client.\n\n{all_fields}",
			'customer_enabled'=> 0, // The account-creation email (with login details) already confirms this to the customer — enable here only if you want a SEPARATE welcome email in addition to it.
			'customer_subject'=> 'Welcome to 6ix Developers — you\'re all set!',
			'customer_body'   => "Hi {client_name},\n\nThanks for completing your onboarding with 6ix Developers! Your services ({services}) are now being set up, and your advisor will be in touch shortly to get started.\n\nThe 6ix Developers team",
		),
		array(
			'key'             => 'budget_change',
			'title'           => 'System: Budget Change',
			'owner_subject'   => 'Budget Change Request — {client_name} ({service_name})',
			'owner_body'      => "{client_name} requested a budget change.\n\n{all_fields}",
			'customer_enabled'=> 1,
			'customer_subject'=> 'Your {service_name} budget has been updated',
			'customer_body'   => "Hi {client_name},\n\nYour monthly budget for {service_name} has been updated to \${new_budget}/mo, effective now.\n\nQuestions about this change? Just reply to this email or reach out to your advisor.\n\nThe 6ix Developers team",
		),
		array(
			'key'             => 'service_added',
			'title'           => 'System: New Service Requested',
			'owner_subject'   => 'New Service Request — {client_name} ({service_name})',
			'owner_body'      => "{client_name} requested a new service.\n\n{all_fields}",
			'customer_enabled'=> 1,
			'customer_subject'=> "We've received your request for {service_name}",
			'customer_body'   => "Hi {client_name},\n\nThanks for requesting {service_name} — we've received it and your advisor will review it shortly. We'll follow up as soon as it's ready to go.\n\nThe 6ix Developers team",
		),
		array(
			'key'             => 'service_activated',
			'title'           => 'System: Service Activated',
			'owner_subject'   => 'Service Activated — {client_name} ({service_name})',
			'owner_body'      => "{service_name} was activated for {client_name}.\n\n{all_fields}",
			'customer_enabled'=> 1,
			'customer_subject'=> 'Your {service_name} is now active!',
			'customer_body'   => "Hi {client_name},\n\nGreat news — {service_name} is now active on your account at \${budget}/mo. Your advisor will be in touch with next steps.\n\nYou can track progress anytime from your dashboard.\n\nThe 6ix Developers team",
		),
		array(
			// Was hardcoded PHP inside Six_Growth_Engine::cron_abandon_initial_message()
			// — the onboarding journey's one automated +30min reach-out. Made
			// editable here so it's no longer the one automated message on the
			// whole site nobody but a developer could change.
			'key'             => 'onboarding_abandon_initial',
			'title'           => 'System: Onboarding Abandoned — 30min Reach-Out',
			'owner_subject'   => '',
			'owner_body'      => '',
			'customer_enabled'=> 1, // admin already got their own copy immediately via on_abandon()'s Odoo activity + FYI email — this template is customer-only (send_admin is forced off at the call site)
			'customer_subject'=> 'Pick up right where you left off',
			'customer_body'   => "Hi {client_name},\n\nIt's Anastasia from 6ix Developers — I noticed you started setting up your account but didn't get a chance to finish.\n\nGood news: your answers are saved, so it only takes a couple of minutes to pick back up: {resume_url}\n\nIf anything was unclear or you had questions, just reply to this email or text me back — happy to help.\n\nBest,\nAnastasia\n6ix Developers",
			'sms_body'        => "Hi {client_name}, it's Anastasia from 6ix Developers — looks like you got interrupted setting up your account. Your progress is saved, pick back up here: {resume_url}",
		),
		array(
			// Sent when the advisor approves the services, which is the moment
			// the strategy questionnaire becomes the client's next action. The
			// link opens the form directly so they never have to remember a
			// portal password to fill it in — that is how a questionnaire
			// never gets completed.
			'key'             => 'strategy_questionnaire',
			'title'           => 'System: Strategy Questionnaire Requested',
			'owner_subject'   => 'Strategy questionnaire sent — {client_name}',
			'owner_body'      => "The strategy questionnaire was sent to {client_name}.\n\nTheir link: {questionnaire_url}\n\n{all_fields}",
			'customer_enabled'=> 1,
			'customer_subject'=> 'Next step: a few questions so we can build your strategy',
			'customer_body'   => "Hi {client_name},\n\nYour audit is done and your services are set up — thank you. There is one more step before we start building.\n\nThe questions below cover the things only you can answer: your story, who your best customers are, what you can and cannot say in your market, and how much content your team can realistically support. They shape the whole strategy, so it is worth doing properly — most people take about fifteen minutes.\n\nOpen the questionnaire here: {questionnaire_url}\n\nYou do not need to log in, and your answers save as you go, so you can stop and come back.\n\nIf anything is unclear, just reply to this email.\n\nThe 6ix Developers team",
		),
		array(
			// The other half of the pair above: the client has handed the
			// questionnaire back. Team-only — there is nothing to tell the
			// client that the page they just submitted hasn't already said,
			// and the advisor is the one who now has work to do.
			'key'             => 'strategy_questionnaire_completed',
			'title'           => 'System: Strategy Questionnaire Completed',
			'owner_subject'   => 'Questionnaire completed — {client_name}',
			'owner_body'      => "{client_name} has completed and submitted their strategy questionnaire — all {questions_total} questions answered, on {submitted_at}.\n\nTheir answers are on their client profile, and the strategy can now be built.\n\n{all_fields}",
			'customer_enabled'=> 0,
			'customer_subject'=> '',
			'customer_body'   => '',
		),
		array(
			// Work landed on the client's site. ONE EMAIL A DAY, covering
			// everything logged since the last one — a session rewriting a
			// page set logs thirty-six entries in two minutes, and the
			// per-row version of this is the abandonment flood again. The
			// batching is in Six_Tracking::send_work_log_digests(); this
			// template only renders.
			'key'             => 'work_logged',
			'title'           => 'System: Work Logged',
			'owner_subject'   => '',
			'owner_body'      => '',
			'customer_enabled'=> 1,
			'customer_subject'=> 'We made {change_count} changes to your site',
			'customer_body'   => "Hi {client_name},\n\nWe've updated your work log. Here's what went live since {since}:\n\n{what_changed}\n\nEach one is on your dashboard with what it said before and what it says now, and how to check it yourself:\n{dashboard_url}\n\nThe 6ix Developers team",
			'sms_body'        => '',
		),
		array(
			// A target the advisor set has been reached. Sent once per
			// target, from whichever path wrote the figure — see
			// Six_Dash_Metrics::announce_target_if_reached(), which holds
			// the "reached just now, and not already announced" logic so
			// this template is only ever rendering.
			//
			// No number is claimed that is not in the merge array, and the
			// body says the figure and the target side by side, because the
			// client can open the dashboard and check both.
			'key'             => 'metric_target_reached',
			'title'           => 'System: Target Reached',
			'owner_subject'   => 'Target reached — {client_name}: {metric}',
			'owner_body'      => "{client_name} has hit the {metric} target on {service_name}.\n\nTarget: {target}\nNow: {current}\n\n{all_fields}",
			'customer_enabled'=> 1,
			'customer_subject'=> 'You have hit your {metric} target',
			'customer_body'   => "Hi {client_name},\n\nYour {metric} target on {service_name} has been reached.\n\nThe target was {target}. You are now at {current}.\n\nYou can see it on your dashboard, and the work carries on from here — a target reached is the point the next one gets set, not the end of the plan.\n\nThe 6ix Developers team",
			'sms_body'        => "Hi {client_name}, your {metric} target on {service_name} has been reached — the target was {target} and you're now at {current}. Details on your dashboard.",
		),
		array(
			// Was hardcoded PHP inside Six_Odoo::sync_form_submission() — the
			// instant auto-text every new website-form/Meta lead gets the
			// moment they land in "New Auto". SMS-only: the email side of a
			// new submission is that form's own confirmation email, sent
			// separately by class-forms-submit.php.
			'key'             => 'form_new_lead_sms',
			'title'           => 'System: New Lead — Instant SMS',
			'owner_subject'   => '',
			'owner_body'      => '',
			'customer_enabled'=> 0, // no email half — see note above
			'customer_subject'=> '',
			'customer_body'   => '',
			// {source_form}, not {form_title} — that tag is reserved by
			// six_forms_merge_tags() for THIS template's own name ("System:
			// New Lead — Instant SMS"), not the website form the lead
			// actually submitted, which is what belongs in this sentence.
			'sms_body'        => "Hi {client_name}, thanks for reaching out to 6ix Developers about {source_form}! One of our specialists will be calling you shortly to help you get started.",
		),
	);
}

add_action( 'wp_loaded', function () {
	// Top up rather than run once. The old guard was a single option flag, so
	// a template added to the defaults later never appeared on a site that had
	// already seeded — it would simply be missing, and six_send_system_email()
	// would log "template not found" at the moment it was needed. The per-key
	// existence check below already makes this idempotent; the flag only
	// decides whether it is worth walking the list at all.
	$sig = md5( implode( ',', wp_list_pluck( six_system_email_seed_defaults(), 'key' ) ) );
	if ( get_option( 'six_system_emails_seeded_sig' ) === $sig ) return;
	update_option( 'six_system_emails_seeded_sig', $sig );
	update_option( 'six_system_emails_seeded_v2', 1 );

	foreach ( six_system_email_seed_defaults() as $f ) {
		if ( get_posts( array( 'post_type' => 'six_form', 'meta_key' => 'six_form_key', 'meta_value' => $f['key'], 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids' ) ) ) continue;

		$post_id = wp_insert_post( array(
			'post_title'  => $f['title'],
			'post_type'   => 'six_form',
			'post_status' => 'publish',
			'post_name'   => $f['key'],
		) );
		if ( ! $post_id || is_wp_error( $post_id ) ) continue;

		update_post_meta( $post_id, 'six_form_key', $f['key'] );
		update_post_meta( $post_id, 'six_form_is_system', 1 );
		update_post_meta( $post_id, 'six_form_fields_json', wp_json_encode( array() ) );
		update_post_meta( $post_id, 'six_form_owner_subject', $f['owner_subject'] );
		update_post_meta( $post_id, 'six_form_owner_body', $f['owner_body'] );
		update_post_meta( $post_id, 'six_form_customer_enabled', $f['customer_enabled'] );
		update_post_meta( $post_id, 'six_form_customer_subject', $f['customer_subject'] );
		update_post_meta( $post_id, 'six_form_customer_body', $f['customer_body'] );
		update_post_meta( $post_id, 'six_form_sms_body', $f['sms_body'] ?? '' );
	}
}, 21 );

/**
 * Lead recovery sequence — the SHARED "Abandoned" stage sequence, fired by
 * class-lead-pipeline.php for ANY lead that lands in Abandoned, regardless
 * of source: a website-form/Meta lead the advisor couldn't reach (manually
 * marked, or auto-swept after the 10-minute call-reminder window), or an
 * onboarding drop-off still not resumed 24 hours later
 * (Six_Growth_Engine::cron_abandon_24h_check()). One unified 3-touch
 * sequence, every touch email+SMS together: immediately on entering
 * Abandoned, again at 3 days, and a final offer at 10 days — all signed as
 * "Anastasia" from 6ix Developers, matching the persona already used in the
 * onboarding flow's own immediate reach-out.
 *
 * {scenario_line} is the one thing that differs by source — callers pass a
 * short, source-specific opener (e.g. "we tried calling after you reached
 * out to us" vs "you started setting up your account") so one template set
 * still reads naturally regardless of where the lead came from, without
 * needing separate templates to maintain for onboarding vs. lead forms.
 *
 * IMPORTANT: touches 2 and 3 below have a PLACEHOLDER offer — edit
 * "lead_recovery_touch1" and "lead_recovery_touch2" under 6ix Portal →
 * Forms with your actual promotion before this goes live.
 *
 * No admin copy is sent per touch (would be 3x noise per lead) —
 * class-lead-pipeline.php always calls these with send_admin=false, but the
 * owner fields are still filled in below in case that's ever turned on.
 */
function six_lead_recovery_seed_defaults() {
	return array(
		array(
			'key'   => 'lead_recovery_touch0',
			'title' => 'System: Abandoned — Touch 1 (immediate)',
			'owner_subject' => 'Abandoned-stage touch 1 sent — {client_name}',
			'owner_body'    => 'Immediate abandoned-stage email+SMS sent to {client_name}.',
			'customer_enabled' => 1,
			'customer_subject' => "Still there, {client_name}?",
			'customer_body'    => "Hi {client_name},\n\n{scenario_line}\n\nNo worries — these things happen! If now's not a good time, just reply to this email or give us a call whenever works for you.\n\nBest,\nAnastasia\n6ix Developers",
			'sms_body'         => "Hi {client_name}, it's Anastasia from 6ix Developers — {scenario_line_sms} Reply here or call us back whenever's convenient!",
		),
		array(
			'key'   => 'lead_recovery_touch1',
			'title' => 'System: Abandoned — Touch 2 (3 days)',
			'owner_subject' => 'Abandoned-stage touch 2 sent — {client_name}',
			'owner_body'    => '3-day abandoned-stage email+SMS sent to {client_name}.',
			'customer_enabled' => 1,
			'customer_subject' => "Still thinking it over, {client_name}?",
			'customer_body'    => "Hi {client_name},\n\nJust checking in again — we'd love to help your business grow. [EDIT ME — add a current offer/promo here if you have one, or leave this as a plain check-in].\n\nReply or call anytime — I'm here whenever you're ready.\n\nBest,\nAnastasia\n6ix Developers",
			'sms_body'         => "Hi {client_name}, Anastasia again from 6ix Developers — still here whenever you're ready to chat about growing your business. Call or reply anytime!",
		),
		array(
			'key'   => 'lead_recovery_touch2',
			'title' => 'System: Abandoned — Touch 3 (10 days, final offer)',
			'owner_subject' => 'Abandoned-stage touch 3 (final) sent — {client_name}',
			'owner_body'    => '10-day final-offer email+SMS sent to {client_name}.',
			'customer_enabled' => 1,
			'customer_subject' => "Last call, {client_name} — this offer won't stay open",
			'customer_body'    => "Hi {client_name},\n\nThis is our last check-in — [EDIT ME — add your final offer/promo + any deadline here].\n\nIf you'd still like to talk, I'm just a reply or call away.\n\nBest,\nAnastasia\n6ix Developers",
			'sms_body'         => "Hi {client_name}, last call from Anastasia at 6ix Developers — [EDIT ME: final offer]. Reply or call if you'd like to chat!",
		),
	);
}

/**
 * Quarterly win-back — one touch, fired by class-lead-pipeline.php against
 * everyone who finished the recovery sequence with no response (Nurture
 * list) plus Lost leads, every quarter.
 */
function six_lead_winback_seed_defaults() {
	return array( array(
		'key'   => 'lead_quarterly_winback',
		'title' => 'System: Quarterly Win-Back',
		'owner_subject' => 'Quarterly win-back sent — {client_name}',
		'owner_body'    => 'Quarterly win-back email sent to {client_name}.',
		'customer_enabled' => 1,
		'customer_subject' => "It's been a while, {client_name} — worth another look?",
		'customer_body'    => "Hi {client_name},\n\nIt's been a few months since we last connected — we've grown a lot since then, and we'd love another chance to show you what 6ix Developers can do for your business: [EDIT ME — add a current offer or recent win/case study here].\n\nJust reply or call if you'd like to reconnect.\n\nThe 6ix Developers team",
		'sms_body'         => '',
	) );
}

add_action( 'wp_loaded', function () {
	if ( get_option( 'six_lead_recovery_seeded_v1' ) ) return;
	update_option( 'six_lead_recovery_seeded_v1', 1 );

	foreach ( array_merge( six_lead_recovery_seed_defaults(), six_lead_winback_seed_defaults() ) as $f ) {
		if ( get_posts( array( 'post_type' => 'six_form', 'meta_key' => 'six_form_key', 'meta_value' => $f['key'], 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids' ) ) ) continue;

		$post_id = wp_insert_post( array(
			'post_title'  => $f['title'],
			'post_type'   => 'six_form',
			'post_status' => 'publish',
			'post_name'   => $f['key'],
		) );
		if ( ! $post_id || is_wp_error( $post_id ) ) continue;

		update_post_meta( $post_id, 'six_form_key', $f['key'] );
		update_post_meta( $post_id, 'six_form_is_system', 1 );
		update_post_meta( $post_id, 'six_form_fields_json', wp_json_encode( array() ) );
		update_post_meta( $post_id, 'six_form_owner_subject', $f['owner_subject'] );
		update_post_meta( $post_id, 'six_form_owner_body', $f['owner_body'] );
		update_post_meta( $post_id, 'six_form_customer_enabled', $f['customer_enabled'] );
		update_post_meta( $post_id, 'six_form_customer_subject', $f['customer_subject'] );
		update_post_meta( $post_id, 'six_form_customer_body', $f['customer_body'] );
		update_post_meta( $post_id, 'six_form_sms_body', $f['sms_body'] );
	}
}, 21 );

/**
 * One-time upgrade for the 7 real lead-capture forms above, now that emails
 * are branded (see class-email-chrome.php):
 *   1. Switch on the customer confirmation email — previously defaulted OFF.
 *   2. Replace a still-default "{all_fields}" owner body with a proper intro
 *      sentence, since the submitted fields now render as their own table
 *      below it (see six_forms_handle_submit()) rather than as inline text.
 * Both only touch a form still at its untouched original default, so a form
 * an admin already customized in its Emails box is never overridden.
 */
add_action( 'wp_loaded', function () {
	if ( get_option( 'six_forms_customer_email_default_on_v1' ) ) return;
	update_option( 'six_forms_customer_email_default_on_v1', 1 );

	foreach ( six_forms_seed_defaults() as $f ) {
		$posts = get_posts( array( 'post_type' => 'six_form', 'meta_key' => 'six_form_key', 'meta_value' => $f['key'], 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids' ) );
		if ( ! $posts ) continue;
		$post_id = $posts[0];
		if ( ! get_post_meta( $post_id, 'six_form_customer_enabled', true ) ) {
			update_post_meta( $post_id, 'six_form_customer_enabled', 1 );
		}
		if ( trim( (string) get_post_meta( $post_id, 'six_form_owner_body', true ) ) === '{all_fields}' ) {
			update_post_meta( $post_id, 'six_form_owner_body', 'A new {form_title} submission was just received on the website — see the details below.' );
		}
	}
}, 22 );
