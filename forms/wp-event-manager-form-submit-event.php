<?php
if (!defined('ABSPATH')) {
	exit; // Exit if accessed directly
}
/**
 * WPEM_Event_Manager_Form_Submit_Event class used to create event submit form and add event data into database.
 */
class WPEM_Event_Manager_Form_Submit_Event extends WP_Event_Manager_Form
{

	public $form_name = 'submit-event';
	public $resume_edit;
	public $steps;
	public $fields;
	protected $event_id;
	protected $preview_event;
	public $form_messages = array();
	/** @var WPEM_Event_Manager_Form_Submit_Event The single instance of the class */
	protected static $_instance = null;
	/**
	 * Main Instance.
	 */
	public static function instance()
	{
		if (is_null(self::$_instance)) {
			self::$_instance = new self();
		}
		return self::$_instance;
	}

	/**
	 * Constructor.
	 */
	public function __construct()
	{

		$this->step = isset($_REQUEST['step'])
			? absint($_REQUEST['step'])
			: 0;

		$this->event_id = isset($_REQUEST['event_id'])
			? absint($_REQUEST['event_id'])
			: 0;
			

		add_action('wp', array($this, 'process'));
		$this->steps = (array) apply_filters('submit_event_steps', array(
			'submit' => array(
				'name' => __('Submit Details', 'wp-event-manager'),
				'view' => array($this, 'submit'),
				'handler' => array($this, 'submit_handler'),
				'priority' => 10
			),

			'preview' => array(
				'name' => __('Preview', 'wp-event-manager'),
				'view' => array($this, 'preview'),
				'handler' => array($this, 'preview_handler'),
				'priority' => 20
			),

			'done' => array(
				'name' => __('Done', 'wp-event-manager'),
				'view' => array($this, 'done'),
				'handler' => array($this, 'preview_handler'),
				'priority' => 30
			)
		));
		uasort($this->steps, array($this, 'sort_by_priority'));
		$this->event_id = !empty($_REQUEST['event_id']) ? absint(wp_unslash($_REQUEST['event_id'])) : 0;
		if (!event_manager_user_can_edit_event($this->event_id)) {
			$this->event_id = 0;
		}
		$step_nonce_ok = false;
		if (!empty($_POST['_wpnonce'])) {
			$step_nonce_ok = wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'edit-event_' . $this->event_id);
		} elseif (!empty($_GET['_wpnonce'])) {
			$step_nonce_ok = wp_verify_nonce(sanitize_key(wp_unslash($_GET['_wpnonce'])), 'edit-event_' . $this->event_id);
		}
		// Get step/event
		if ($step_nonce_ok && isset($_POST['step'])) {
			$step_value = sanitize_text_field(wp_unslash($_POST['step']));
			$this->step = is_numeric($step_value) ? max(absint($step_value), 0) : array_search($step_value, array_keys($this->steps));
		} elseif ($step_nonce_ok && !empty($_GET['step'])) {
			$step_value = sanitize_text_field(wp_unslash($_GET['step']));
			$this->step = is_numeric($step_value) ? max(absint($step_value), 0) : array_search($step_value, array_keys($this->steps));
		}

		// Allow resuming from cookie.
		$this->resume_edit = false;
		if (!isset($_GET['new']) && ('before' === get_option('event_manager_paid_listings_flow') || !$this->event_id) && !empty($_COOKIE['wp-event-manager-submitting-event-id']) && !empty($_COOKIE['wp-event-manager-submitting-event-key'])) {
			$event_id = absint($_COOKIE['wp-event-manager-submitting-event-id']);
			$event_status = get_post_status($event_id);
			if ('preview' === $event_status && esc_attr(get_post_meta($event_id, '_submitting_key', true)) === $_COOKIE['wp-event-manager-submitting-event-key']) {
				$this->event_id = $event_id;
			}
		}
		// Load event details
		if ($this->event_id) {
			$event_status = get_post_status($this->event_id);
			if ('expired' === $event_status) {
				if (!event_manager_user_can_edit_event($this->event_id)) {
					$this->event_id = 0;
					$this->step = 0;
				}
			} elseif (
				!in_array(
					$event_status,
					apply_filters(
						'event_manager_valid_submit_event_statuses',
						array('preview', 'pending', 'draft', 'auto-draft')
					)
				)
			) {
				$this->event_id = 0;
				$this->step = 0;
			}
		}
		add_filter('submit_event_form_fields', array($this, 'add_event_thumbnail_field'));
	}

	/**
	 * Get the submitted event ID.
	 * @return int
	 */
	public function get_event_id()
	{
		return absint($this->event_id);
	}

	/**
	 * init_fields function.
	 */
	public function init_fields()
	{
		if ($this->fields) {
			return;
		}

		$this->fields = $this->get_default_event_fields();

		// Unset organizer or venue if disabled
		$organizer_enabled = get_option('enable_event_organizer');
		$organizer_submit_page = get_option('event_manager_submit_organizer_form_page_id', false);
		if (!$organizer_enabled || !$organizer_submit_page)
			unset($this->fields['organizer']['event_organizer_ids']);

		$venue_enabled = get_option('enable_event_venue');
		$venue_submit_page = get_option('event_manager_submit_venue_form_page_id', false);
		if (!$venue_enabled || !$venue_submit_page)
			unset($this->fields['venue']['event_venue_ids']);

		// Unset timezone field if setting is site wise timezone
		$timezone_setting = get_option('event_manager_timezone_setting', 'site_timezone');
		if ($timezone_setting != 'each_event') {
			unset($this->fields['event']['event_timezone']);
		}
		return $this->fields;
	}

	/**
	 * This function will initilize default fields and return as array.
	 * @return fields Array
	 **/
	public function get_default_event_fields()
	{

		$current_user_id = get_current_user_id();

		$allowed_registration_method = get_option('event_manager_allowed_registration_method', '');
		switch ($allowed_registration_method) {
			case 'email':
				$registration_method_label = __('Registration email', 'wp-event-manager');
				$registration_method_placeholder = __('you@yourdomain.com', 'wp-event-manager');
				break;
			case 'url':
				$registration_method_label = __('Registration URL', 'wp-event-manager');
				$registration_method_placeholder = __('http://', 'wp-event-manager');
				break;
			default:
				$registration_method_label = __(' Registration email ID / website URL', 'wp-event-manager');
				$registration_method_placeholder = __('Enter an email address or website URL', 'wp-event-manager');
				$registration_method_description = __('Attendee will register through email ID or external website.', 'wp-event-manager');
				break;
		}
		// Organizer description
		if (is_admin()) {
			/* translators: %s: link to manage organizers */
			$organizer_text = __("If it doesn't show organizer(s). Manage your organizer(s) from %s.", 'wp-event-manager');
			$organizer_link = '<a href="post-new.php?post_type=event_organizer" target="_blank" class="wpem_add_organizer_popup wpem-modal-button" data-modal-id="wpem_add_organizer_popup">' . esc_html__('here', 'wp-event-manager') . '</a>';
		} else {
			/* translators: %s: link to manage organizers */
			$organizer_text = __("If it doesn't show organizer(s). Manage your organizer(s) from %s.", 'wp-event-manager');
			$organizer_link = '<a href="#" onclick="javascript:void(0);" class="wpem_add_organizer_popup wpem-modal-button" data-modal-id="wpem_add_organizer_popup">' . esc_html__('here', 'wp-event-manager') . '</a>';
		}

		$organizer_description = '<div class="wpem-alert wpem-mt-2 wpem-mb-0 wpem-p-0">' .
			sprintf($organizer_text, $organizer_link) .
			'</div>';

		// Venue description
		if (is_admin()) {
			/* translators: %s: link to manage venues */
			$venue_text = __("If it doesn't show venue(s). Manage your venue(s) from %s.", 'wp-event-manager');
			$venue_link = '<a href="post-new.php?post_type=event_venue" target="_blank" class="wpem_add_venue_popup wpem-modal-button" data-modal-id="wpem_add_venue_popup">' . esc_html__('here', 'wp-event-manager') . '</a>';
		} else {
			/* translators: %s: link to manage venues */
			$venue_text = __("If it doesn't show venue(s). Manage your venue(s) from %s.", 'wp-event-manager');
			$venue_link = '<a href="#" onclick="javascript:void(0);" class="wpem_add_venue_popup wpem-modal-button" data-modal-id="wpem_add_venue_popup">' . esc_html__('here', 'wp-event-manager') . '</a>';
		}

		$venue_description = '<div class="wpem-alert wpem-mt-2 wpem-mb-0 wpem-p-0">' .
			sprintf($venue_text, $venue_link) .
			'</div>';

		// Get default organizer
		$default_organizer = get_option('default_organizer');
		$default_organizer = is_array($default_organizer) ? $default_organizer : array($default_organizer);

		// Get default venue
		$default_venue = get_option('default_venue');

		// Get default address
		$default_address = get_option('default_address');

		return apply_filters('submit_event_form_fields', array(
			'event' => array(
				'event_title' => array(
					'label' => __('Event Title', 'wp-event-manager'),
					'type' => 'text',
					'required' => true,
					'placeholder' => __('Event title', 'wp-event-manager'),
					'priority' => 1,
					'visibility' => 1,
				),

				'event_type' => array(
					'label' => __('Event Type', 'wp-event-manager'),
					'type' => 'term-select',
					'required' => true,
					'placeholder' => '',
					'priority' => 2,
					'default' => 'meeting-or-networking-event',
					'taxonomy' => 'event_listing_type',
					'visibility' => 1,
				),

				'event_category' => array(
					'label' => __('Event Category', 'wp-event-manager'),
					'type' => 'term-select',
					'required' => true,
					'placeholder' => '',
					'priority' => 3,
					'default' => '',
					'taxonomy' => 'event_listing_category',
					'visibility' => 1,
				),

				'event_online' => array(
					'label' => __('Online Event', 'wp-event-manager'),
					'type' => 'radio',
					'default' => 'no',
					'options' => array(
						'yes' => __('Yes', 'wp-event-manager'),
						'no' => __('No', 'wp-event-manager')
					),
					'priority' => 4,
					'required' => true,
					'visibility' => 1,
					'tabgroup' => 2,
				),

				'event_pincode' => array(
					'label' => __('Zip Code', 'wp-event-manager'),
					'type' => 'text',
					'required' => true,
					'placeholder' => __('Please enter zip code(Area code)', 'wp-event-manager'),
					'priority' => 5,
					'visibility' => 1,
					'tabgroup' => 2,
				),

				'event_location' => array(
					'label' => __('Event Location', 'wp-event-manager'),
					'type' => 'text',
					'default' => $default_address,
					'required' => true,
					'placeholder' => __('Location for google map', 'wp-event-manager'),
					'priority' => 6,
					'visibility' => 1,
					'tabgroup' => 2,
				),

				'event_country' => array(
					'label' => __('Event Country', 'wp-event-manager'),
					'type' => 'select',
					'required' => true,
					'placeholder' => __('Event Country', 'wp-event-manager'),
					'priority' => 7,
					'visibility' => 1,
					'options' => wpem_get_all_countries(),
					'tabgroup' => 2,
				),

				'event_banner' => array(
					'label' => __('Event Banner', 'wp-event-manager'),
					'type' => 'file',
					'required' => true,
					'placeholder' => '',
					'priority' => 8,
					'ajax' => true,
					'multiple' => get_option('event_manager_user_can_add_multiple_banner') == 1 ? true : false,
					'allowed_mime_types' => array(
						'jpg' => 'image/jpeg',
						'jpeg' => 'image/jpeg',
						'gif' => 'image/gif',
						'png' => 'image/png'
					),
					'visibility' => 1,
					'tabgroup' => 1,
				),

				'event_description' => array(
					'label' => __('Description', 'wp-event-manager'),
					'type' => 'wp-editor',
					'required' => true,
					'placeholder' => '',
					'priority' => 9,
					'visibility' => 1,
				),

				'registration' => array(
					'label' => $registration_method_label,
					'type' => 'text',
					'required' => true,
					'placeholder' => $registration_method_placeholder,
					'description' => $registration_method_description,
					'priority' => 10,
					'visibility' => 1,
					'tabgroup' => 4,
				),

				'event_video_url' => array(
					'label' => __('Video URL', 'wp-event-manager'),
					'type' => 'text',
					'required' => false,
					'placeholder' => __('Please enter event video url', 'wp-event-manager'),
					'priority' => 11,
					'visibility' => 1,
					'tabgroup' => 1,
				),

				'event_start_date' => array(
					'label' => __('Start Date', 'wp-event-manager'),
					'placeholder' => __('Please enter event start date', 'wp-event-manager'),
					'type' => 'date',
					'priority' => 12,
					'required' => true,
					'visibility' => 1,
					'tabgroup' => 1,
					'tabgroup' => 3,
				),

				'event_start_time' => array(
					'label' => __('Start Time', 'wp-event-manager'),
					'placeholder' => __('Please enter event start time', 'wp-event-manager'),
					'type' => 'time',
					'priority' => 13,
					'required' => true,
					'visibility' => 1,
					'tabgroup' => 3,
				),

				'event_end_date' => array(
					'label' => __('End Date', 'wp-event-manager'),
					'placeholder' => __('Please enter event end date', 'wp-event-manager'),
					'type' => 'date',
					'priority' => 14,
					'required' => true,
					'visibility' => 1,
					'tabgroup' => 3,
				),

				'event_end_time' => array(
					'label' => __('End Time', 'wp-event-manager'),
					'placeholder' => __('Please enter event end time', 'wp-event-manager'),
					'type' => 'time',
					'priority' => 15,
					'required' => true,
					'visibility' => 1,
					'tabgroup' => 3,
				),

				'event_ticket_options' => array(
					'label' => __('Ticket Options', 'wp-event-manager'),
					'type' => 'radio',
					'default' => 'free',
					'options' => array(
						'paid' => __('Paid', 'wp-event-manager'),
						'free' => __('Free', 'wp-event-manager')
					),
					'priority' => 16,
					'required' => true,
					'visibility' => 1,
					'tabgroup' => 4,
				),

				'event_ticket_price' => array(
					'label' => __('Ticket Price', 'wp-event-manager'),
					'placeholder' => __('Please enter ticket price', 'wp-event-manager'),
					'type' => 'text',
					'priority' => 17,
					'required' => true,
					'visibility' => 1,
					'tabgroup' => 4,
				),

				'event_registration_deadline' => array(
					'label' => __('Registration Deadline', 'wp-event-manager'),
					'type' => 'date',
					'required' => false,
					'placeholder' => __('Please enter registration deadline', 'wp-event-manager'),
					'priority' => 18,
					'visibility' => 1,
					'tabgroup' => 4,
				),

				'event_timezone' => array(
					'label' => __('Event timezone', 'wp-event-manager'),
					'placeholder' => __('Please select timezone for event', 'wp-event-manager'),
					'type' => 'timezone',
					'priority' => 19,
					'required' => true,
					'class' => 'event-manager-category-dropdown',
					'default' => '+5:00',
					'visibility' => 1,
					'tabgroup' => 1,
				),

				'enable_health_guideline' => array(
					'label' => __('Enable Health Guidelines', 'wp-event-manager'),
					'type' => 'radio',
					'default' => 'no',
					'options' => array(
						'yes' => __('Yes', 'wp-event-manager'),
						'no' => __('No', 'wp-event-manager')
					),
					'priority' => 20,
					'required' => true,
					'visibility' => 1,
					'tabgroup' => 10,
				),

				'event_health_guidelines' => array(
					'label' => __('Health Guidelines', 'wp-event-manager'),
					'type' => 'switch',
					'options' => array(
						'face_masks_required' => __('Face masks required', 'wp-event-manager'),
						'temperature_checked' => __('Temperature will be checked at entrance', 'wp-event-manager'),
						'physical_distance' => __('Physical distance maintained event', 'wp-event-manager'),
						'event_sanitized' => __('Event area sanitized before event', 'wp-event-manager'),
						'event_outside' => __('Event is held outside', 'wp-event-manager'),
						'vaccination_required' => __('Vaccination Required', 'wp-event-manager'),
					),
					'priority' => 21,
					'required' => false,
					'visibility' => 1,
					'tabgroup' => 10,
				),

				'enable_health_guideline_other' => array(
					'label' => __('Other Additional Health Guidelines', 'wp-event-manager'),
					'type' => 'radio',
					'default' => 'no',
					'options' => array(
						'yes' => __('Yes', 'wp-event-manager'),
						'no' => __('No', 'wp-event-manager')
					),
					'priority' => 22,
					'required' => true,
					'visibility' => 1,
					'tabgroup' => 10,
				),

				'event_health_guidelines_other' => array(
					'label' => __('Other Additional Health Guidelines', 'wp-event-manager'),
					'placeholder' => __('Please specify other health guidelines', 'wp-event-manager'),
					'type' => 'text',
					'priority' => 23,
					'required' => false,
					'visibility' => 1,
					'tabgroup' => 10,
				),
			),

			'organizer' => array(
				'event_organizer_ids' => array(
					'label' => __('Organizer', 'wp-event-manager'),
					'type' => 'multiselect',
					'default' => $default_organizer,
					'options' => apply_filters('wpem_set_organizer_ids', ($current_user_id) ? wpem_get_all_organizer_array($current_user_id) : []),
					'description' => $organizer_description,
					'priority' => 24,
					'required' => false,
					'visibility' => 1,
					'tabgroup' => 1,
				),
			),

			'venue' => array(
				'event_venue_ids' => array(
					'label' => __('Venues', 'wp-event-manager'),
					'type' => 'multiselect',
					'default' => $default_venue,
					'options' => apply_filters('wpem_set_venue_ids', ($current_user_id) ? wpem_get_all_venue_array($current_user_id, '', true) : ['' => __('Select Venue', 'wp-event-manager')]),
					'description' => $venue_description,
					'priority' => 25,
					'required' => false,
					'visibility' => 1,
					'tabgroup' => 2,
				),
			)
		));
	}

	/**
	 * Validate the posted fields.
	 *
	 * @return bool on success, WP_ERROR on failure
	 */
	protected function validate_fields($values)
	{
		$this->fields = apply_filters('wpem_before_submit_event_form_validate_fields', $this->fields, $values);

		foreach ($this->fields as $group_key => $group_fields) {
			// This filter need to apply for remove required attributes when option online event selected and ticket price.
			if (isset($group_fields['event_online'])) {
				if (isset($values[$group_key]['event_online']) && $values[$group_key]['event_online'] == 'yes') {
					$group_fields['event_venue_name']['required'] = false;
					$group_fields['event_address']['required'] = false;
					$group_fields['event_pincode']['required'] = false;
					$group_fields['event_location']['required'] = false;
					$group_fields['event_country']['required'] = false;
					unset($values[$group_key]['event_venue_name']);
					unset($values[$group_key]['event_address']);
					unset($values[$group_key]['event_pincode']);
					unset($values[$group_key]['event_location']);
					unset($values[$group_key]['event_country']);
				}
			}
			if (isset($group_fields['event_ticket_options'])) {
				if (isset($values[$group_key]['event_ticket_options']) && $values[$group_key]['event_ticket_options'] == 'free') {
					$group_fields['event_ticket_price']['required'] = false;
					unset($values[$group_key]['event_ticket_price']);
				}
			}

			foreach ($group_fields as $key => $field) {
				if (!isset($values[$group_key][$key]))
					continue;
				if (!is_user_logged_in() && isset($field['type']) && $field['type'] === 'media-library-image') {
					$field['required'] = false;
				}
				if (isset($field['visibility']) && empty($field['visibility']))
					continue;
				if ($field['required'] && empty($values[$group_key][$key])) {
					return new WP_Error('validation-error', sprintf(wp_kses('%s is a required field.', 'wp-event-manager'), esc_attr($field['label'])));
				}

				if (!empty($field['taxonomy']) && in_array($field['type'], array('term-checklist', 'term-select', 'term-multiselect'), true)) {

					if (is_array($values[$group_key][$key])) {
						$check_value = array_map('absint', $values[$group_key][$key]);
					} else {
						$check_value = empty($values[$group_key][$key]) ? [] : [absint($values[$group_key][$key])];
					}

					foreach ($check_value as $term) {
						if (!term_exists($term, $field['taxonomy'])) {
							return new WP_Error(
								'validation-error',
								sprintf(
									/* translators: %s: field label. */
									__('%s is invalid.', 'wp-event-manager'),
									esc_html($field['label'])
								)
							);
						}
					}
				}

				if (isset($field['type']) && 'file' === $field['type'] && !empty($field['allowed_mime_types'])) {
					if (is_array($values[$group_key][$key])) {
						$check_value = array_filter($values[$group_key][$key]);
					} else {
						$check_value = array_filter(array($values[$group_key][$key]));
					}

					if (!empty($check_value)) {
						foreach ($check_value as $file_url) {
							$file_url = current(explode('?', $file_url));
							$file_info = wp_check_filetype($file_url);
							if (!is_numeric($file_url) && $file_info && !in_array($file_info['type'], $field['allowed_mime_types'])) {
								throw new Exception(sprintf(
									wp_kses('" %s " (filetype %s) needs to be one of the following file types: %s', 'wp-event-manager'),
									esc_attr($field['label']),
									esc_attr($file_info['ext']),
									implode(', ', array_map('esc_attr', array_keys($field['allowed_mime_types'])))
								));
							}
						}
					}
				}
			}
		}

		if (isset($values['event']['event_start_date']) && !empty($values['event']['event_start_date']) && isset($values['event']['event_end_date']) && !empty($values['event']['event_end_date'])) {
			// Get date and time setting defined in admin panel Event listing -> Settings -> Date & Time formatting
			$datepicker_date_format = WP_Event_Manager_Date_Time::get_datepicker_format();

			// Covert datepicker format  into php date() function date format
			$php_date_format = WP_Event_Manager_Date_Time::get_view_date_format_from_datepicker_date_format($datepicker_date_format);

			$event_start_date = WP_Event_Manager_Date_Time::date_parse_from_format($php_date_format, $values['event']['event_start_date']);
			$event_start_date = !empty($event_start_date) ? $event_start_date : $values['event']['event_start_date'];

			$event_end_date = WP_Event_Manager_Date_Time::date_parse_from_format($php_date_format, $values['event']['event_end_date']);
			$event_end_date = !empty($event_end_date) ? $event_end_date : $values['event']['event_end_date'];

			if ($event_start_date > $event_end_date)
				return new WP_Error('validation-error', __('Event end date must be greater than the event start date.', 'wp-event-manager'));
		}

		// Registration method
		if (isset($values['event']['registration']) && !empty($values['event']['registration'])) {
			$allowed_registration_method = get_option('event_manager_allowed_registration_method', '');
			$values['event']['registration'] = str_replace(' ', '+', $values['event']['registration']);

			switch ($allowed_registration_method) {
				case 'email':
					if (!is_email($values['event']['registration'])) {
						throw new Exception(esc_attr_e('Please enter a valid registration email address.', 'wp-event-manager'));
					}
					break;
				case 'url':
					// Prefix http if needed
					if (!strstr($values['event']['registration'], 'http:') && !strstr($values['event']['registration'], 'https:')) {
						$values['event']['registration'] = 'http://' . $values['event']['registration'];
					}
					if (!filter_var($values['event']['registration'], FILTER_VALIDATE_URL)) {
						throw new Exception(esc_attr_e('Please enter a valid registration URL.', 'wp-event-manager'));
					}
					break;
				default:
					if (!is_email($values['event']['registration'])) {
						// Prefix http if needed
						if (!strstr($values['event']['registration'], 'http:') && !strstr($values['event']['registration'], 'https:')) {
							$values['event']['registration'] = 'http://' . $values['event']['registration'];
						}
						if (!filter_var($values['event']['registration'], FILTER_VALIDATE_URL)) {
							throw new Exception(esc_attr__('Please enter a valid registration email address or URL.', 'wp-event-manager'));
						}

					}
					break;
			}
		}

		return apply_filters('submit_event_form_validate_fields', true, $this->fields, $values);
	}

	/**
	 * add event thumbnail field.
	 */
	function add_event_thumbnail_field($fields)
	{
		$event_form_fields = get_option('event_manager_submit_event_form_fields');
		$event_field_count = 0;
		if (isset($event_form_fields['event']) && !empty($event_form_fields['event'])) {
			$event_field_count = count($event_form_fields['event']);
		}

		if (get_option('event_manager_upload_custom_thumbnail', false)) {
			$fields['event']['event_thumbnail'] = array(
				'label' => __('Event Thumbnail', 'wp-event-manager'),
				'type' => 'file',
				'required' => true,
				'placeholder' => '',
				'priority' => $event_field_count + 1,
				'ajax' => true,
				'allowed_mime_types' => array(
					'jpg' => 'image/jpeg',
					'jpeg' => 'image/jpeg',
					'gif' => 'image/gif',
					'png' => 'image/png',
				),
				'visibility' => 1,
				'tabgroup' => 1,
			);
		}
		return $fields;
	}

	/**
	 * Gets event types.
	 */
	private function event_types()
	{
		$options = array();
		$terms = wpem_get_event_listing_types();
		foreach ($terms as $term) {
			$options[$term->slug] = $term->name;
		}
		return $options;
	}

	/**
	 * Submit Step.
	 */
	public function submit()
	{
		// Init fields
		// $this->init_fields(); We dont need to initialize with this function because of field edior
		// Now field editor function will return all the fields 
		// Get merged fields from db and default fields.
		$this->wpem_merge_with_custom_fields('frontend');
		$default_fields = $this->get_default_event_fields();

		// Get date and time setting defined in admin panel Event listing -> Settings -> Date & Time formatting
		$datepicker_date_format = WP_Event_Manager_Date_Time::get_datepicker_format();

		// Covert datepicker format  into php date() function date format
		$php_date_format = WP_Event_Manager_Date_Time::get_view_date_format_from_datepicker_date_format($datepicker_date_format);

		// Load data if neccessary
		if ($this->event_id) {
			$event = get_post($this->event_id);
			foreach ($this->fields as $group_key => $group_fields) {
				foreach ($group_fields as $key => $field) {
					switch ($key) {
						case 'event_title':
							$this->fields[$group_key][$key]['value'] = esc_attr($event->post_title);
							break;

						case 'event_description':
							$this->fields[$group_key][$key]['value'] = wp_kses_post($event->post_content);
							break;

						case 'organizer_logo':
							$this->fields[$group_key][$key]['value'] = has_post_thumbnail($event->ID) ? get_post_thumbnail_id($event->ID) : esc_url(get_post_meta($event->ID, '_' . $key, true));
							break;

						case ($key == 'event_start_date' || $key == 'event_end_date'):
							$event_date = esc_html(get_post_meta($event->ID, '_' . $key, true));
							$default_date_format = WP_Event_Manager_Date_Time::get_datepicker_format();
							$default_date_format = WP_Event_Manager_Date_Time::get_view_date_format_from_datepicker_date_format($default_date_format);
							if (isset($event_date) && $event_date != "") {
								$this->fields[$group_key][$key]['value'] = gmdate($default_date_format, strtotime($event_date));
							} else {
								$this->fields[$group_key][$key]['value'] = '';
							}
							break;

						case 'event_type':
							$this->fields[$group_key][$key]['value'] = wp_get_object_terms($event->ID, 'event_listing_type', array('fields' => 'ids'));
							break;
						case 'event_organizer_ids':
							$this->fields[$group_key][$key]['value'] = get_post_meta($event->ID, '_' . $key, true);
							break;
						case 'event_venue_ids':
							$this->fields[$group_key][$key]['value'] = get_post_meta($event->ID, '_' . $key, true);
							break;
						case 'event_category':
							$this->fields[$group_key][$key]['value'] = wp_get_object_terms($event->ID, 'event_listing_category', array('fields' => 'ids'));
							break;

						default:
							$this->fields[$group_key][$key]['value'] = get_post_meta($event->ID, '_' . $key, true);
							break;
					}
					if (!empty($field['taxonomy'])) {
						$this->fields[$group_key][$key]['value'] = wp_get_object_terms($event->ID, esc_attr($field['taxonomy']), array('fields' => 'ids'));
					}

					if (!empty($field['type']) && $field['type'] == 'date') {
						$event_date = esc_html(get_post_meta($event->ID, '_' . $key, true));
						if (!empty($event_date)) {
							$this->fields[$group_key][$key]['value'] = gmdate($php_date_format, strtotime($event_date));
						}
					}

					if (!empty($field['type']) && $field['type'] == 'button') {
						if (isset($this->fields[$group_key][$key]['value']) && empty($this->fields[$group_key][$key]['value'])) {
							$this->fields[$group_key][$key]['value'] = esc_attr($field['placeholder']);
						}
					}
				}
			}

			$this->fields = apply_filters('submit_event_form_fields_get_event_data', $this->fields, $event);
			// Get user meta
		} elseif (is_user_logged_in()) {
			// Verify nonce before checking submit_event
			$submit_event_present = false;
			if (!empty($_POST['_wpnonce'])) {
				$nonce_verified = wp_verify_nonce(sanitize_key(wp_unslash($_POST['_wpnonce'])), 'edit-event_' . $this->event_id);
				if ($nonce_verified) {
					$submit_event_present = !empty($_POST['submit_event']);
				}
			}
			if ($submit_event_present) {
				return;
			}

			if (!empty($this->fields['event']['registration'])) {
				$allowed_registration_method = get_option('event_manager_allowed_registration_method', '');
				if ($allowed_registration_method !== 'url') {
					$current_user = wp_get_current_user();
					$this->fields['event']['registration']['value'] = sanitize_email($current_user->user_email);
				}
			}
			$this->fields = apply_filters('submit_event_form_fields_get_user_data', $this->fields, get_current_user_id());
		}

		// Unset timezone field if setting is site wise timezone
		$timezone_setting = get_option('event_manager_timezone_setting', 'site_timezone');
		if ($timezone_setting == 'each_event') {
			$this->fields['event']['event_timezone'] = $default_fields['event']['event_timezone'];
		}

		wp_enqueue_script('wp-event-manager-event-submission');
		wpem_get_event_manager_template('event-submit.php', array(
			'form' => esc_attr($this->form_name),
			'event_id' => esc_attr($this->get_event_id()),
			'resume_edit' => $this->resume_edit,
			'action' => esc_url($this->get_action()),
			'event_fields' => $this->get_fields('event'),
			'wpem_organizer_fields' => $this->get_fields('organizer'),
			'wpem_venue_fields' => $this->get_fields('venue'),
			'step' => esc_attr($this->get_step()),
			'submit_button_text' => apply_filters('submit_event_form_submit_button_text', __('Preview', 'wp-event-manager')),
		));
	}

	/**
	 * Submit Step is posted.
	 */
	public function submit_handler()
	{
		try {
			// Init fields
			// $this->init_fields(); We dont need to initialize with this function because of field edior
			// Now field editor function will return all the fields 
			// Get merged fields from db and default fields.
			$this->wpem_merge_with_custom_fields('frontend');
			// Get posted values
			$values = $this->get_posted_fields();

			// Verify nonce before processing form submission
			if (!empty($_POST) && (empty($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_key(wp_unslash($_POST['_wpnonce'])), 'edit-event_' . $this->event_id))) {
				return;
			}

			if (empty($_POST['submit_event'])) {
				return;
			}
			// Validate required
			if (is_wp_error(($return = $this->validate_fields($values)))) {
				throw new Exception($return->get_error_message());
			}
			// Account creation
			if (!is_user_logged_in()) {
				$create_account = false;
				if (event_manager_enable_registration()) {
					if (event_manager_user_requires_account()) {
						if (!event_manager_generate_username_from_email() && empty($_POST['create_account_username'])) {
							throw new Exception(__('Please enter a username.', 'wp-event-manager'));
						}
						if (empty($_POST['create_account_email'])) {
							throw new Exception(__('Please enter your email address.', 'wp-event-manager'));
						}
						if (empty($_POST['create_account_email'])) {
							throw new Exception(__('Please enter your email address.', 'wp-event-manager'));
						}
					}
					if (!event_manager_use_standard_password_setup_email() && !empty($_POST['create_account_password'])) {
						if (empty($_POST['create_account_password_verify']) || $_POST['create_account_password_verify'] !== $_POST['create_account_password']) {
							throw new Exception(__('Passwords must match.', 'wp-event-manager'));
						}
						if (!event_manager_validate_new_password(wp_kses_post(wp_unslash($_POST['create_account_password'])))) {
							$password_hint = sanitize_text_field(event_manager_get_password_rules_hint());
							if ($password_hint) {
								throw new Exception(sprintf(wp_kses('Invalid Password: %s', 'wp-event-manager'), esc_attr($password_hint)));
							} else {
								throw new Exception(__('Password is not valid.', 'wp-event-manager'));
							}
						}
					}

					if (!empty($_POST['create_account_email'])) {
						$create_account = wp_event_manager_create_account(array(
							'username' => (event_manager_generate_username_from_email() || empty($_POST['create_account_username'])) ? '' : sanitize_user(wp_unslash($_POST['create_account_username'])),
							'password' => (event_manager_use_standard_password_setup_email() || empty($_POST['create_account_password'])) ? '' : wp_kses_post(wp_unslash($_POST['create_account_password'])),
							'email' => sanitize_email(wp_unslash($_POST['create_account_email'])),
							'role' => get_option('event_manager_registration_role', 'organizer')
						));
					}
				}

				if (is_wp_error($create_account)) {
					throw new Exception($create_account->get_error_message());
				}
			}
			if (event_manager_user_requires_account() && !is_user_logged_in()) {
				throw new Exception(__('You must be signed in to post a new listing.', 'wp-event-manager'));
			}

			$event_title = html_entity_decode($values['event']['event_title']);
			$event_description = html_entity_decode($values['event']['event_description']);
			$event_title = wp_strip_all_tags($event_title);

			$this->save_event($event_title, $event_description, $this->event_id ? '' : 'preview', $values);

			$this->update_event_data($values);
			// Successful, show next step
			$this->step++;
			$url = add_query_arg(
				array(
					'step' => $this->step,
					'event_id' => $this->event_id,
				),
				get_permalink()
			);

			wp_safe_redirect($url);
			exit;
		} catch (Exception $e) {
			$this->add_error($e->getMessage());
			return;
		}
	}

	/**
	 * Update or create a event listing from posted data.
	 *
	 * @param  string $post_title
	 * @param  string $post_content
	 * @param  string $status
	 * @param  array $values
	 * @param  bool $update_slug
	 */
	public function save_event($post_title, $post_content, $status = 'preview', $values = array(), $update_slug = true)
	{
		$event_data = array(
			'post_title' => sanitize_text_field($post_title),
			'post_content' => wp_kses_post($post_content),
			'post_type' => 'event_listing',
			'comment_status' => apply_filters('event_manager_allowed_comment', 'closed'),
		);
		if ($update_slug) {
			$event_slug = array();
			// Prepend with event type
			if (apply_filters('submit_event_form_prefix_post_name_with_event_type', true) && !empty($values['event']['event_type'])) {
				if (is_array($values['event']['event_type'])) {

					$event_type = array_values($values['event']['event_type'])[0];
					if (is_int($event_type)) {
						$event_type_taxonomy = get_term($values['event']['event_type'][0]);
						$event_type = $event_type_taxonomy->name;
					}
					$event_slug[] = $event_type;
				} else {

					$event_type = $values['event']['event_type'];
					if (is_int($event_type)) {
						$event_type_taxonomy = get_term($values['event']['event_type']);
						$event_type = $event_type_taxonomy->name;
					}
					$event_slug[] = $event_type;
				}
			}
			$event_slug[] = sanitize_title($post_title);
			$event_slugs = isset($event_slug[1]) ? $event_slug[1] : '';
			$event_data['post_name'] = apply_filters('submit_event_form_save_slug_data', $event_slugs);
		}
		if ($status) {
			$event_data['post_status'] = $status;
		}
		$event_data = apply_filters('submit_event_form_save_event_data', $event_data, $post_title, $post_content, $status, $values);
		if ($this->event_id) {
			$event_data['ID'] = $this->event_id;
			wp_update_post($event_data);
		} else {
			$this->event_id = wp_insert_post($event_data);
			if (!headers_sent()) {
				$submitting_key = uniqid();
				setcookie('wp-event-manager-submitting-event-id', $this->event_id, 0, COOKIEPATH, COOKIE_DOMAIN, false, true);
				setcookie('wp-event-manager-submitting-event-key', $submitting_key, 0, COOKIEPATH, COOKIE_DOMAIN, false, true);
				update_post_meta($this->event_id, '_submitting_key', $submitting_key);
			}
		}
	}
	/**
	 * Create an attachment.
	 * @param  string $attachment_url
	 * @return int attachment id
	 */
	protected function create_attachment($attachment_url)
	{
		include_once(ABSPATH . 'wp-admin/includes/image.php');
		include_once(ABSPATH . 'wp-admin/includes/media.php');

		$upload_dir = wp_upload_dir();
		$attachment_url = esc_url($attachment_url, array('http', 'https'));
		if (empty($attachment_url)) {
			return 0;
		}

		$attachment_url_parts = wp_parse_url($attachment_url);
		if (false !== strpos($attachment_url_parts['path'], '../')) {
			return 0;
		}
		$attachment_url = sprintf('%s://%s%s', $attachment_url_parts['scheme'], $attachment_url_parts['host'], $attachment_url_parts['path']);
		$attachment_url = str_replace(array($upload_dir['baseurl'], WP_CONTENT_URL, site_url('/')), array($upload_dir['basedir'], WP_CONTENT_DIR, ABSPATH), $attachment_url);
		if (empty($attachment_url) || !is_string($attachment_url)) {
			return 0;
		}

		$attachment = array(
			'post_title' => sanitize_text_field(get_the_title($this->event_id)),
			'post_content' => '',
			'post_status' => 'inherit',
			'post_parent' => $this->event_id,
			'guid' => $attachment_url
		);

		if ($info = wp_check_filetype($attachment_url)) {
			$attachment['post_mime_type'] = $info['type'];
		}

		$attachment_id = wp_insert_attachment($attachment, $attachment_url, $this->event_id);

		if (!is_wp_error($attachment_id)) {
			wp_update_attachment_metadata($attachment_id, wp_generate_attachment_metadata($attachment_id, $attachment_url));
			return $attachment_id;
		}

		return 0;
	}
	/**
	 * Set event meta + terms based on posted values.
	 *
	 * @param  array $values
	 */
	public function update_event_data($values)
	{
		$current_user_id = get_current_user_id();

		// Set defaults
		add_post_meta($this->event_id, '_cancelled', 0, true);
		add_post_meta($this->event_id, '_featured', 0, true);
		$maybe_attach = array();

		// Get date and time setting defined in admin panel Event listing -> Settings -> Date & Time formatting
		$datepicker_date_format = WP_Event_Manager_Date_Time::get_datepicker_format();

		// Covert datepicker format  into php date() function date format
		$php_date_format = WP_Event_Manager_Date_Time::get_view_date_format_from_datepicker_date_format($datepicker_date_format);

		$ticket_type = '';
		$recurre_event = '';
		// Loop fields and save meta and term data
		foreach ($this->fields as $group_key => $group_fields) {
			foreach ($group_fields as $key => $field) {
				if (isset($field['visibility']) && empty($field['visibility']) ):
					continue;
				endif;
				// Save taxonomies
				if (!empty($field['taxonomy'])) {
					if (is_array($values[$group_key][$key])) {
						wp_set_object_terms($this->event_id, $values[$group_key][$key], $field['taxonomy'], false);
					} else {
						wp_set_object_terms($this->event_id, array($values[$group_key][$key]), $field['taxonomy'], false);
					}
					// Oragnizer logo is a featured image
				} elseif ('event_thumbnail' === $key) {
					$attachment_id = is_numeric($values[$group_key][$key]) ? absint($values[$group_key][$key]) : $this->create_attachment($values[$group_key][$key]);
					set_post_thumbnail($this->event_id, $attachment_id);
					update_post_meta($this->event_id, '_' . $key, $values[$group_key][$key]);
				} elseif ('organizer_logo' === $key) {
					$attachment_id = is_numeric($values[$group_key][$key]) ? absint($values[$group_key][$key]) : $this->create_attachment($values[$group_key][$key]);
					if (empty($attachment_id)) {
						delete_post_thumbnail($this->event_id);
					} else {
						set_post_thumbnail($this->event_id, $attachment_id);
					}
					update_user_meta(get_current_user_id(), '_organizer_logo', $attachment_id);

					// Save meta data
				} elseif (isset($field['type']) && 'multidate' === $field['type']) {
					if (isset($values[$group_key][$key]) && is_array($values[$group_key][$key])) {
						$dates = array_map('sanitize_text_field', $values[$group_key][$key]);
						$dates = array_filter($dates);
						$dates = array_map(function ($date) {
							return gmdate('Y-m-d', strtotime($date));
						}, $dates);
						$dates = implode(',', $dates);
						update_post_meta($this->event_id, '_' . $key, $dates);
					} else {
						update_post_meta($this->event_id, '_' . $key, '');
					}
				} elseif (isset($field['type']) && 'multiweek' === $field['type']) {
					if (isset($values[$group_key][$key]) && is_array($values[$group_key][$key])) {
						$weeks = array_map('sanitize_text_field', $values[$group_key][$key]);
						$weeks = array_filter($weeks);
						$weeks = implode(',', $weeks);
						update_post_meta($this->event_id, '_' . $key, $weeks);
					} else {
						update_post_meta($this->event_id, '_' . $key, '');
					}
				}
				// Save event start date according to mysql date format with event start time
				elseif ($key === 'event_start_date') {
					if (isset($values[$group_key][$key]) && !empty($values[$group_key][$key]) && !empty($values[$group_key][$key])) {

						if (isset($values[$group_key]['event_start_time']) && !empty($values[$group_key]['event_start_time']))
							$start_time = WP_Event_Manager_Date_Time::get_db_formatted_time($values[$group_key]['event_start_time']);
						else
							$start_time = '';
						// Combine event start date value with event start time 
						$date = $values[$group_key][$key] . ' ' . $start_time;

						// Convert date and time value into DB formatted format and save eg. 1970-01-01 00:00:00
						$date_dbformatted = WP_Event_Manager_Date_Time::date_parse_from_format($php_date_format . ' H:i:s', $date);
						$date_dbformatted = !empty($date_dbformatted) ? $date_dbformatted : $date;

						update_post_meta($this->event_id, '_' . $key, $date_dbformatted);
					} else
						update_post_meta($this->event_id, '_' . $key, $values[$group_key][$key]);
				} elseif ($key === 'event_end_date') {
					// Save event end date according to mysql date format with event end time
					if (isset($values[$group_key][$key]) && !empty($values[$group_key][$key]) && isset($values[$group_key]['event_end_time'])) {

						if (isset($values[$group_key]['event_end_time']) && !empty($values[$group_key]['event_end_time']))
							$end_time = WP_Event_Manager_Date_Time::get_db_formatted_time($values[$group_key]['event_end_time']);
						else
							$end_time = '';

						// Combine event start date value with event start time 
						$date = $values[$group_key][$key] . ' ' . $end_time;

						// Convert date and time value into DB formatted format and save eg. 1970-01-01 00:00:00
						$date_dbformatted = WP_Event_Manager_Date_Time::date_parse_from_format($php_date_format . ' H:i:s', $date);
						$date_dbformatted = !empty($date_dbformatted) ? $date_dbformatted : $date;

						update_post_meta($this->event_id, '_' . $key, $date_dbformatted);
					} else {
						update_post_meta($this->event_id, '_' . $key, $values[$group_key][$key]);
					}

					/*
					 * When user change event data from front side than we update expiry date as per event end date
					 */
					$event_expiry_date = wpem_get_event_expiry_date($this->event_id);
					update_post_meta($this->event_id, '_event_expiry_date', $event_expiry_date);

				} elseif ($key == 'event_organizer_ids') {
					$organizer_ids = array();
					if ($current_user_id) {
						foreach ((array) $values[$group_key][$key] as $organizer_id) {
							$organizer_id = absint($organizer_id);
							$organizer = get_post($organizer_id);

							if (
								!$organizer
								|| 'event_organizer' !== $organizer->post_type
								|| (absint($organizer->post_author) !== $current_user_id && !current_user_can('edit_post', $organizer_id))
							) {
								continue;
							}

							$organizer_ids[] = $organizer_id;
							$my_post = array(
								'ID' => $organizer_id,
								'post_author' => $current_user_id,
								'post_status' => 'publish',
							);
							wp_update_post($my_post);
						}
					}
					update_post_meta($this->event_id, '_' . $key, $organizer_ids);
				} elseif ($key == 'event_venue_ids') {
					$venue_ids = array();
					if ($current_user_id && !empty($values[$group_key][$key])) {
						foreach ((array) $values[$group_key][$key] as $venue_id) {
							$venue_id = absint($venue_id);
							$venue = get_post($venue_id);

							if (
								!$venue
								|| 'event_venue' !== $venue->post_type
								|| (absint($venue->post_author) !== $current_user_id && !current_user_can('edit_post', $venue_id))
							) {
								continue;
							}

							$venue_ids[] = $venue_id;
							$my_post = array(
								'ID' => $venue_id,
								'post_author' => $current_user_id,
								'post_status' => 'publish',
							);
							wp_update_post($my_post);

							update_post_meta($venue_id, '_venue_location', sanitize_text_field($values['event']['event_location']));
							update_post_meta($venue_id, '_venue_zipcode', sanitize_text_field($values['event']['event_pincode']));
						}
					}
					update_post_meta($this->event_id, '_' . $key, $venue_ids);
				} elseif (isset($field['type']) && $field['type'] == 'date') {
					$date = $values[$group_key][$key];
					if (!empty($date)) {
						//Convert date and time value into DB formatted format and save eg. 1970-01-01
						$date_dbformatted = WP_Event_Manager_Date_Time::date_parse_from_format($php_date_format, $date);
						$date_dbformatted = !empty($date_dbformatted) ? $date_dbformatted : $date;
						update_post_meta($this->event_id, '_' . $key, $date_dbformatted);
					} else {
						update_post_meta($this->event_id, '_' . $key, '');
					}
				} elseif (isset($field['type']) && $field['type'] == 'time') {
					$time = $values[$group_key][$key];
					if (!empty($time)) {
						// Convert date and time value into DB formatted format and save eg. 1970-01-01
						$time_dbformatted = WP_Event_Manager_Date_Time::get_db_formatted_time($time);
						$time_dbformatted = !empty($time_dbformatted) ? $time_dbformatted : $time;
						update_post_meta($this->event_id, '_' . $key, $time_dbformatted);
					} else {
						update_post_meta($this->event_id, '_' . $key, '');
					}
				} elseif (isset($field['type']) && 'url' === $field['type']) {
					update_post_meta($this->event_id, '_' . $key, esc_url($values[$group_key][$key]));

				} elseif (isset($field['type']) && 'email' === $field['type']) {
					update_post_meta($this->event_id, '_' . $key, sanitize_email($values[$group_key][$key]));

				} elseif (isset($field['type']) && 'text' === $field['type']) {
					update_post_meta($this->event_id, '_' . $key, wp_strip_all_tags(html_entity_decode($values[$group_key][$key])));
				} else {
					update_post_meta($this->event_id, '_' . $key, $values[$group_key][$key]);
					if ('_' . $key == '_event_ticket_options' && $values[$group_key][$key] == 'free') {
						$ticket_type = $values[$group_key][$key];
					}
					// Set event online or not
					if ($key == 'event_online') {
						$event_online = $values[$group_key][$key];
					}
					// Handle attachments.
					if (isset($field['type']) && 'file' === $field['type']) {
						if (is_array($values[$group_key][$key])) {
							foreach ($values[$group_key][$key] as $file_url) {
								$maybe_attach[] = $file_url;
							}
						} else {
							$maybe_attach[] = $values[$group_key][$key];
						}
					}
				}
			}
		}

		// Delete location meta if event is online
		if (isset($event_online) && $event_online == 'yes') {
			delete_post_meta($this->event_id, '_event_location');
			delete_post_meta($this->event_id, '_event_pincode');
			delete_post_meta($this->event_id, '_event_country');
		}

		$maybe_attach = array_filter($maybe_attach);
		// Handle attachments
		if (sizeof($maybe_attach) && apply_filters('event_manager_attach_uploaded_files', true)) {

			// Get attachments
			$attachments = get_posts('post_parent=' . $this->event_id . '&post_type=attachment&fields=ids&numberposts=-1');
			$attachment_urls = array();
			// Loop attachments already attached to the event
			foreach ($attachments as $attachment_key => $attachment) {
				$attachment_urls[] = wp_get_attachment_url($attachment);
			}
			foreach ($maybe_attach as $key => $attachment_url) {
				if (!in_array($attachment_url, $attachment_urls) && !is_numeric($attachment_url)) {
					$attachment_id = $this->create_attachment($attachment_url);

					/*
					 * set first image of banner as a thumbnail
					 */
					/*if($key == 0){
						set_post_thumbnail($this->event_id, $attachment_id);
					}*/
				}
			}
		}
		// Reset meta value if ticket type is free
		if ($ticket_type == 'free') {
			update_post_meta($this->event_id, '_event_ticket_price', '');
		}
		// And user meta to save time in future
		if (is_user_logged_in()) {
			update_user_meta(get_current_user_id(), '_organizer_name', isset($values['organizer']['organizer_name']) ? $values['organizer']['organizer_name'] : '');
			update_user_meta(get_current_user_id(), '_organizer_website', isset($values['organizer']['organizer_website']) ? $values['organizer']['organizer_website'] : '');
			update_user_meta(get_current_user_id(), '_organizer_tagline', isset($values['organizer']['organizer_tagline']) ? $values['organizer']['organizer_tagline'] : '');
			update_user_meta(get_current_user_id(), '_organizer_twitter', isset($values['organizer']['organizer_twitter']) ? $values['organizer']['organizer_twitter'] : '');
			update_user_meta(get_current_user_id(), '_organizer_logo', isset($values['organizer']['organizer_logo']) ? $values['organizer']['organizer_logo'] : '');
			update_user_meta(get_current_user_id(), '_organizer_video', isset($values['organizer']['organizer_video']) ? $values['organizer']['organizer_video'] : '');
		}
		do_action('event_manager_update_event_data', $this->event_id, $values);
	}

	/**
	 * Preview Step.
	 */
	public function preview()
	{
		global $post, $event_preview;
		if ($this->event_id) {
			$event_preview = true;
			$action = $this->get_action();
			$post = get_post($this->event_id);
			setup_postdata($post);
			$post->post_status = 'preview';
			wpem_get_event_manager_template('event-preview.php', array('form' => $this));
			wp_reset_postdata();
		}
	}

	/**
	 * Preview Step Form handler
	 */
	public function preview_handler()
	{
		// Verify nonce before processing form data
		if (!empty($_POST) && (empty($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_key(wp_unslash($_POST['_wpnonce'])), 'edit-event_' . $this->event_id))) {
			return;
		}
		if (!$_POST) {
			return;
		}
		// Edit = show submit form again
		if (!empty($_POST['edit_event'])) {
			$this->step--;
		}
		// Continue = change event status then show next screen
		if (!empty($_POST['continue'])) {
			$event = get_post($this->event_id);
			if (in_array($event->post_status, array('preview', 'expired'))) {
				// Reset expiry
				// delete_post_meta( $event->ID, '_event_expiry_date');
				// Update event listing
				$update_event = array();
				$update_event['ID'] = $event->ID;
				$update_event['post_status'] = apply_filters('submit_event_post_status', get_option('event_manager_submission_requires_approval') ? 'pending' : 'publish', $event);
				$update_event['post_date'] = current_time('mysql');
				$update_event['post_date_gmt'] = current_time('mysql', 1);
				wp_update_post($update_event);
			}
			if ('before' === get_option('event_manager_paid_listings_flow')) {
				// Only hijack the flow if the paid listings addon is active AND it actually has
				// packages available for purchase. Without this check, sites that enable the
				// addon but haven't created any package product yet were being redirected to
				// the WooCommerce checkout/cart page even though no package was ever selected.
				if (class_exists('WPEM_WC_Paid_Listings_Submit_Event_Form') && WPEM_WC_Paid_Listings_Submit_Event_Form::get_packages()) {
					$is_user_pkg = WPEM_WC_Paid_Listings_Submit_Event_Form::is_current_user_package();

					$package_processed = WPEM_WC_Paid_Listings_Submit_Event_Form::process_package(
						WPEM_WC_Paid_Listings_Submit_Event_Form::get_current_package_id(),
						$is_user_pkg,
						$this->event_id
					);


					if ($is_user_pkg) {
						$this->step++;

						$wp_post_types = get_post_types(array('_builtin' => false), 'objects');
						$event_singular = esc_attr($wp_post_types['event_listing']->labels->singular_name);
						$wpem_custom_message = get_option('wpem_event_submit_success_message');
						if (empty($wpem_custom_message)) {
							/* translators: %s: The type or name of the listing submitted. */
							$wpem_custom_message = __('%s submitted successfully. Your listing will be visible once approved.', 'wp-event-manager');
						}

						$this->form_messages[] = array(
							'type' => 'success',
							'message' => sprintf($wpem_custom_message, get_the_title($this->event_id))
						);


						return;
					}

					// New package - checkout. Only redirect if a package was actually
					// processed/added to the cart; otherwise fall through to the normal step flow.
					if ($package_processed) {
						wp_safe_redirect(get_permalink(wc_get_page_id('checkout')));
						exit;
					}
				}
			}
			$this->step++;
			$url = add_query_arg(
				array(
					'step' => $this->step,
					'event_id' => $this->event_id,
				),
				get_permalink()
			);

			wp_safe_redirect($url);
			exit;
		}
	}

	/**
	 * Done Step.
	 */
	public function done()
	{
		do_action('event_manager_event_submitted', $this->event_id);
		wpem_get_event_manager_template('event-submitted.php', array('event' => get_post($this->event_id)));
	}

	/**
	 * Get user selected fields from the field editor.
	 *
	 * @return fields Array
	 */
	public function get_event_manager_fieldeditor_fields()
	{
		return apply_filters('event_manager_submit_event_form_fields', get_option('event_manager_submit_event_form_fields', false));
	}

	/**
	 * This function will initilize default fields and return as array.
	 * @return fields Array
	 **/
	public function get_default_fields()
	{

		if (empty($this->fields)) {
			// Make sure fields are initialized and set
			$this->init_fields();
		}
		return $this->fields;
	}


	/**
	 * This function will set event id for invoking event object.
	 * @return $id
	 **/
	public function set_id($id)
	{
		$this->event_id = $id;
		return $this->event_id;
	}

	/**
	 * This function will get event id for invoking event object.
	 * @return $id
	 **/
	public function get_id()
	{
		if (empty($this->event_id))
			$this->event_id = 0;
		return $this->event_id;
	}

}