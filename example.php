<?php
/**
 * A shipping plugin called "example". This is the main file of the plugin.
 *
 * In HikaShop, shipping plugins are standard Joomla plugins of the "hikashopshipping" group.
 * The entry point for any shipping plugin is always the class defined in this file.
 */

// We highly recommend extending the hikashopShippingPlugin class.
// This class provides many helper methods (loadShippingCache, setShippingCache, getOrderPackage, etc.)
// that simplify the integration with any shipping carrier and ensure compatibility across Joomla versions.
class plgHikashopshippingExample extends hikashopShippingPlugin
{
	/**
	 * Whether the plugin supports multiple instances.
	 * If true, the shop owner can create multiple "example" shipping methods in the backend, each with its own settings.
	 */
	public $multiple = true;

	/**
	 * The internal name of the plugin.
	 * CRITICAL: This MUST match the name of the PHP file (example.php -> 'example').
	 */
	public $name = 'example';

	/**
	 * Whether to use the internal HikaShop shipping cache.
	 * Recommended to true for API-based plugins to avoid redundant calls during the same request.
	 * It can be set to false for testing purposes
	 */
	public $use_cache = true;

	/**
	 * This array defines the configuration fields visible in the HikaShop backend (Shipping method edition).
	 * HikaShop automatically generates the form based on this array.
	 */
	public $pluginConfig = array(
		'api_key' => array("API Key", 'input'), // Dummy API key for the example
		'environment' => array('ENVIRONMENT', 'list',
			array(
				'test' => 'Sandbox (Test)',
				'prod' => 'Production'
			)
		),
		'services' => array('SHIPPING_SERVICES', 'checkbox',
			array(
				'standard' => 'Standard Delivery',
				'express' => 'Express Delivery (24h)',
				'pickup' => 'Pickup at Location'
			)
		),
		'min_weight' => array("HIKA_MIN_WEIGHT", 'input', '0'),
		'max_weight' => array("HIKA_MAX_WEIGHT", 'input', '100'),
		'base_price' => array("Base Price", 'input', '10'),
		'price_per_kg' => array("Price per kg", 'input', '2'),
		'group_package' => array('GROUP_PACKAGE', 'boolean', '1'), // Whether to group items into as few packages as possible
		'parcel_max_weight' => array('PARCEL_MAX_WEIGHT', 'input', '30'), // Max weight per parcel
		'debug' => array('DEBUG', 'boolean', '0')
	);

	/**
	 * The constructor.
	 */
	public function __construct(&$subject, $config)
	{
		parent::__construct($subject, $config);
	}

	/**
	 * This method is used by HikaShop to display the list of available services
	 * when configuring the shipping method in the backend.
	 */
	public function shippingMethods(&$main)
	{
		$methods = array();
		if (!empty($main->shipping_params->services)) {
			// Get all available services as defined in $pluginConfig['services']
			$available = $this->pluginConfig['services'][2];
			foreach ($main->shipping_params->services as $serviceCode) {
				if (isset($available[$serviceCode])) {
					// Format: [PluginID-ServiceCode] => Service Name
					$methods[$main->shipping_id . '-' . $serviceCode] = $available[$serviceCode];
				}
			}
		}
		return $methods;
	}

	/**
	 * This is the main function of the plugin, triggered during the checkout to display shipping rates.
	 *
	 * @param object $order The current order object (including cart products and shipping address)
	 * @param array $dbrates The list of shipping method instances from the database
	 * @param array $usable_rates The list where you must add your calculated rates
	 * @param array $messages The list where you can add error or information messages
	 */
	public function onShippingDisplay(&$order, &$dbrates, &$usable_rates, &$messages)
	{
		// 1. Basic check: we need a shipping address to calculate rates
		if (empty($order->shipping_address)) {
			return true;
		}

		// 2. Cache check: If using an API, avoid redundant calls if the order hasn't changed.
		if ($this->loadShippingCache($order, $usable_rates, $messages)) {
			return true;
		}

		// 3. Load the instances of this plugin available for the current zones/user
		$local_usable_rates = array();
		$local_messages = array();
		$ret = parent::onShippingDisplay($order, $dbrates, $local_usable_rates, $local_messages);
		if ($ret === false) {
			return false;
		}

		$cache_usable_rates = array();
		$cache_messages = array();

		// 4. Loop through each configured instance in the backend (e.g., "Example Shipping 1")
		foreach ($local_usable_rates as $rate) {
			
			// Validation: Require API Key
			if (empty($rate->shipping_params->api_key)) {
				$cache_messages['api_key_missing'] = 'Please configure the Example API Key.';
				continue;
			}

			// Validation: Weight limits for the whole order
			if ($order->weight < (float)$rate->shipping_params->min_weight || $order->weight > (float)$rate->shipping_params->max_weight) {
				$cache_messages['weight_out_of_range'] = JText::sprintf('SHIPPING_WEIGHT_OUT_OF_RANGE', $rate->shipping_name);
				continue;
			}

			/**
			 * 5. DATA PREPARATION FOR THE CARRIER API
			 * Like in the DHL plugin, we need to gather all the information requested by the carrier:
			 * - The items to ship (split into parcels)
			 * - The destination address (User)
			 * - The origin address (Store)
			 */

			// Validation: Weight and Dimensions are usually mandatory for API calls.
			if ($order->weight <= 0) {
				$cache_messages['weight_missing'] = JText::_('SHIPPING_WEIGHT_REQUIRED');
				continue;
			}

			
			/**
			 * ADVANCED: MULTI-PACKAGE CALCULATION
			 * We split the order into multiple parcels if they exceed the max weight allowed per parcel.
			 */
			$limitations = array(
				'w' => (float)$rate->shipping_params->parcel_max_weight,
				'unit' => !empty($rate->shipping_params->group_package) ? 0 : 1
			);
			
			// getOrderPackage handles the tedious work of fitting your products into parcels 
			// based on the max weight/dimensions allowed by the carrier.
			$packages = $this->getOrderPackage($order, array('weight_unit' => 'kg', 'limit' => $limitations));
			if (empty($packages)) {
				$cache_messages['no_package'] = 'No valid package could be created.';
				continue;
			}

			// B. PREPARE THE RECEIVER ADDRESS (The Customer)
			// $order->shipping_address contains the standard HikaShop address object.
			$receiver = array(
				'city' => $order->shipping_address->address_city,
				'post_code' => $order->shipping_address->address_post_code,
				'country_code' => $order->shipping_address->address_country_code_2, // 2-letters ISO code
				'street' => $order->shipping_address->address_street
			);

			// C. SEND THE REQUEST TO THE CARRIER API
			// We pass the API key, the environment, the destination, and the parcels.
			$apiResponse = $this->callCarrierApi($rate, $receiver, $packages);

			if (!$apiResponse || empty($apiResponse['rates'])) {
				$this->writeToLog('API Error: No rates returned for this destination.');
				$cache_messages['api_error'] = 'The carrier could not provide rates for this address.';
				continue;
			}

			/**
			 * 6. MAP API RESULTS TO HIKASHOP USABLE RATES
			 * The API typically returns a list of services (Standard, Express, etc.) with their costs.
			 */
			foreach ($apiResponse['rates'] as $apiRate) {
				// Only show services that the shop owner enabled in the plugin settings
				if (!in_array($apiRate['id'], $rate->shipping_params->services)) {
					continue;
				}

				$new_rate = clone($rate);
				
				// Apply the price returned by the API
				$new_rate->shipping_price = (float)$apiRate['price'];
				
				// Set the specific service name and ID
				$new_rate->shipping_name .= ' - ' . $apiRate['name'];
				$new_rate->shipping_id .= '-' . $apiRate['id'];

				// Add delivery time/ETA information to the description if available
				if (!empty($apiRate['eta'])) {
					$new_rate->shipping_description .= '<br/>' . JText::sprintf('SHIPPING_DELIVERY_DELAY', $apiRate['eta']);
				}

				/**
				 * 7. ADVANCED: PICKUP LOCATION SELECTION
				 * If this service is a "pickup" service, we want to allow the user to select
				 * their preferred pickup location directly on the checkout page.
				 * HikaShop allows this via the "custom_html" property of the rate object.
				 */
				if ($apiRate['id'] == 'pickup') {
					$new_rate->custom_html = $this->getPickupHtml($order, $new_rate);
				}

				// Finalize and add to the list
				$usable_rates[$new_rate->shipping_id] = $new_rate;
				$cache_usable_rates[$new_rate->shipping_id] = $new_rate;
			}
		}

		// 8. Save results to cache to improve performance
		$this->setShippingCache($order, $cache_usable_rates, $cache_messages);
		
		// Add messages to the main list
		foreach ($cache_messages as $k => $msg) {
			$messages[$k] = $msg;
		}

		return true;
	}

	/**
	 * Demo of a custom HTML block for pickup locations.
	 * This shows how to add interactive elements (dropdowns, maps, etc.) to the shipping list.
	 * 
	 * DATA FLOW EXPLANATION:
	 * 1. The HTML generated here is displayed under the shipping rate in the checkout.
	 * 2. When the user changes the selection, we use "window.checkout.submitShipping()" to 
	 *    save the selection in the user's session (via AJAX).
	 * 3. During the final order creation, the data is retrieved in "onBeforeOrderCreate".
	 * 
	 * WAREHOUSE SUPPORT:
	 * HikaShop supports multi-warehouse shipping. Each rate can be associated with a specific 
	 * warehouse. The custom data must be nested under the warehouse ID to avoid conflicts.
	 */
	protected function getPickupHtml($order, $rate)
	{
		// 1. Prepare the input name with warehouse support
		// Format: checkout[shipping][custom][WAREHOUSE_ID][SHIPPING_ID][FIELD_NAME]
		$warehousePart = isset($order->shipping_warehouse_id) ? '[' . $order->shipping_warehouse_id . ']' : '';
		$inputName = 'checkout[shipping][custom]' . $warehousePart . '[' . $rate->shipping_id . '][pickup_id]';

		// 2. Load the currently selected value (if any) from the cart params
		// This ensures the selection is preserved if the page refreshes.
		$selectedValue = '';
		if (!empty($order->cart->cart_params->shipping)) {
			$warehouseId = isset($order->shipping_warehouse_id) ? $order->shipping_warehouse_id : 0;
			if (isset($order->cart->cart_params->shipping->$warehouseId->{$rate->shipping_id}->pickup_id)) {
				$selectedValue = $order->cart->cart_params->shipping->$warehouseId->{$rate->shipping_id}->pickup_id;
			}
		}

		// 3. Generate the HTML
		$html = '<div class="example_pickup_container" style="margin-top:10px; padding:15px; border:1px solid #007bff; border-radius:4px; background:#f0f7ff;">';
		$html .= '<h5 style="margin:0 0 10px 0; color:#0056b3;">' . JText::_('SELECT_YOUR_PICKUP_LOCATION') . '</h5>';
		
		// The "onchange" trigger is crucial: it tells HikaShop to save the custom data via AJAX immediately.
		$html .= '<select name="' . $inputName . '" class="hikashop_field_dropdown" onchange="if(window.checkout && window.checkout.submitShipping) window.checkout.submitShipping();" style="width:100%; max-width:400px; padding:8px;">';
		$html .= '<option value="">-- ' . JText::_('PLEASE_SELECT') . ' --</option>';

		/**
		 * 4. GET LOCATIONS FROM CARRIER
		 * Instead of hardcoding, we call a dedicated method that should fetch 
		 * locations from the carrier API based on the user's address.
		 */
		$locations = $this->getPickupLocations($order, $rate);
		foreach ($locations as $loc) {
			$selected = ($selectedValue == $loc['id']) ? 'selected' : '';
			$html .= '<option value="' . $loc['id'] . '" ' . $selected . '>' . $loc['name'] . '</option>';
		}

		$html .= '</select>';
		
		$html .= '<p style="font-size:0.9em; margin-top:8px; color:#666;">' . JText::_('PICKUP_HINT_TEXT') . '</p>';
		$html .= '</div>';
		
		return $html;
	}

	/**
	 * Fetches available pickup locations from the carrier API.
	 * 
	 * @param object $order Current order
	 * @param object $rate Current plugin instance
	 * @return array List of locations with ID and Name
	 */
	protected function getPickupLocations($order, $rate)
	{
		/**
		 * 1. API PAYLOAD PREPARATION
		 * Usually, carriers require at least the destination Postcode and Country 
		 * to return the nearest points.
		 */
		$postcode = $order->shipping_address->address_post_code;
		$country = $order->shipping_address->address_country_code_2;

		// 2. MOCK API CALL
		// In a real plugin, you would use CURL here.
		// e.g., $this->callCarrierApi($rate, 'points', array('zip' => $postcode, 'cc' => $country));

		// 3. MOCK RESPONSE
		// We return an array of locations.
		return array(
			array('id' => 'loc_1', 'name' => 'Central Station Parcel Locker (24/7) - ' . $postcode),
			array('id' => 'loc_2', 'name' => 'Main Street Grocery Store (8am-8pm)'),
			array('id' => 'loc_3', 'name' => 'City Hall Post Office (9am-5pm)')
		);
	}

	/**
	 * Mocks an API request to a shipping carrier.
	 * In a real plugin (like DHL), this would use CURL to send a JSON or XML payload.
	 * 
	 * @param object $rate Current plugin instance (contains API key and settings)
	 * @param array $receiver Destination address data
	 * @param array $packages List of parcels (dimensions and weights)
	 */
	protected function callCarrierApi($rate, $receiver, $packages)
	{
		// 1. Prepare the API endpoint
		$baseUrl = ($rate->shipping_params->environment == 'test') ? "https://test.api.com" : "https://api.com";
		
		/**
		 * 2. BUILD THE PAYLOAD
		 * Most modern carriers (DHL, UPS, etc.) expect a nested object:
		 * - 'shipper': Your company info from plugin settings
		 * - 'recipient': The $receiver array we prepared
		 * - 'packages': The $packages array
		 */
		$payload = array(
			'apiKey' => $rate->shipping_params->api_key,
			'origin' => array(
				'country' => 'FR', // Usually from plugin settings or shop config
				'zip' => '75001'
			),
			'destination' => $receiver,
			'parcels' => $packages
		);

		// 3. LOG THE REQUEST (if debug mode is on)
		if (!empty($rate->shipping_params->debug)) {
			$this->writeToLog('API Request to ' . $baseUrl);
			$this->writeToLog($payload);
		}

		// 4. PERFORM THE CURL CALL
		// In a real plugin, you would use:
		// $curl = curl_init($baseUrl . '/getRates');
		// curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload));
		// ...
		
		// 5. MOCK SUCCESS RESPONSE
		// Returning a structure that our onShippingDisplay can easily iterate through.
		return array(
			'status' => 'success',
			'rates' => array(
				array('id' => 'standard', 'name' => 'Home Delivery', 'price' => 12.50, 'eta' => '2-3 days'),
				array('id' => 'express', 'name' => 'Next Day Air', 'price' => 24.00, 'eta' => '1 day'),
				array('id' => 'pickup', 'name' => 'Locker Pickup', 'price' => 8.00, 'eta' => '2 days')
			)
		);
	}

	/**
	 * Sets default values when saving a new shipping method of this type in the backend.
	 */
	public function getShippingDefaultValues(&$element)
	{
		$element->shipping_name = 'Example Shipping';
		$element->shipping_description = 'Professional and reliable delivery.';
		$element->shipping_images = 'example';
		$element->shipping_params->services = array('standard', 'express');
		$element->shipping_params->base_price = 10;
		$element->shipping_params->price_per_kg = 2;
		$element->shipping_params->parcel_max_weight = 30;
		$element->shipping_params->group_package = 1;
	}

	/**
	 * This function is triggered just BEFORE the order is saved in the database.
	 * It's the perfect place to transfer custom data from the temporary cart session 
	 * into the final order record.
	 * 
	 * @param object $order The order being created.
	 * @param boolean $do Set to false to cancel the order creation.
	 */
	public function onBeforeOrderCreate(&$order, &$do)
	{
		// 1. Skip if no shipping is selected
		if (empty($order->order_shipping_id)) {
			return;
		}

		/**
		 * 2. UNDERSTANDING CART CUSTOM PARAMS
		 * When HikaShop processes the checkout form, it automatically stores any data 
		 * submitted with the name "checkout[shipping][custom][WAREHOUSE_ID][SHIPPING_ID][FIELD]"
		 * into "$order->cart->cart_params->shipping".
		 */
		if (empty($order->cart->cart_params->shipping)) {
			return;
		}

		$shipping_data = $order->cart->cart_params->shipping;
		
		/**
		 * 3. VALIDATING SELECTION
		 * We need to verify that the selected shipping method for each warehouse 
		 * belongs to this plugin before we save its custom data.
		 */
		$selectedMethods = $order->cart->cart_shipping_ids; // Array of "ShippingID@WarehouseID"
		
		foreach ($selectedMethods as $selected) {
			list($methodId, $warehouseId) = explode('@', $selected);
			
			// Check if we have custom data for this warehouse and this specific method
			if (isset($shipping_data->$warehouseId->$methodId)) {
				$custom = $shipping_data->$warehouseId->$methodId;
				
				// If a pickup location was selected
				if (!empty($custom->pickup_id)) {
					// Initialize the order_shipping_params object if needed
					if (empty($order->order_shipping_params)) {
						$order->order_shipping_params = new stdClass();
					}
					
					// If multiple warehouses are used, you might want to store locations per warehouse
					if (empty($order->order_shipping_params->pickup_locations)) {
						$order->order_shipping_params->pickup_locations = array();
					}
					
					$order->order_shipping_params->pickup_locations[$warehouseId] = $custom->pickup_id;
					
					// Also store a flat value for simplicity if only one warehouse is likely
					$order->order_shipping_params->pickup_location = $custom->pickup_id;
					
					$this->writeToLog('Order #' . $order->order_number . ': Saved pickup location ' . $custom->pickup_id . ' for warehouse ' . $warehouseId);
				}
			}
		}

		/**
		 * 4. OPTIONAL: MANDATORY SELECTION CHECK
		 * If you want to force the user to select a pickup location before they can 
		 * place the order, you can do it here.
		 */
		/*
		if ($this->needsPickup($order) && empty($order->order_shipping_params->pickup_location)) {
			$app = JFactory::getApplication();
			$app->enqueueMessage('Please select a pickup location.', 'error');
			$do = false; // Cancels order creation
		}
		*/
	}

	/**
	 * Triggered when an order is updated in the backend or completed in the frontend.
	 * This is the ideal place to trigger automated shipping label generation.
	 * 
	 * @param object $order The order being updated.
	 * @param boolean $send_email Whether an email will be sent to the customer.
	 */
	public function onAfterOrderUpdate(&$order, &$send_email)
	{
		// 1. Check if the order status has changed to a status that triggers shipping
		// (e.g., from 'confirmed' to 'shipped').
		$targetStatus = 'shipped';
		
		$isTarget = ($order->order_status == $targetStatus);
		$wasTarget = (!empty($order->old) && $order->old->order_status == $targetStatus);

		// We only export if it's NEWLY set to 'shipped'
		if ($isTarget && !$wasTarget) {
			$this->exportToCarrier($order);
		}
	}

	/**
	 * This is triggered when an order is first created.
	 */
	public function onAfterOrderCreate(&$order, &$send_email)
	{
		// If the order is created already as 'shipped' (rare but possible), we export it as well.
		if ($order->order_status == 'shipped') {
			$this->exportToCarrier($order);
		}
	}

	/**
	 * Mock of an automated export to a carrier API.
	 * In a real-world scenario, you would send the order details to the API
	 * and receive a tracking number and a PDF label link in return.
	 */
	protected function exportToCarrier($order)
	{
		// 1. Log the initiation
		$this->writeToLog('Initiating export for Order #' . $order->order_number);
		
		/**
		 * 2. API CALL
		 * In a real plugin, you would build a "Booking" request here.
		 * Don't forget to include the pickup location if one was selected!
		 */
		$pickupLocation = !empty($order->order_shipping_params->pickup_location) ? $order->order_shipping_params->pickup_location : 'Standard Home Delivery';
		
		// 3. MOCK RESPONSE
		$trackingNumber = 'EXP-' . strtoupper(uniqid());
		$labelUrl = 'https://api.carrier.com/labels/' . $trackingNumber . '.pdf';

		/**
		 * 4. SAVING TRACKING INFORMATION
		 * HikaShop orders have a standard "order_shipping_number" field for tracking.
		 * We use the Order Class helper to save it.
		 */
		$orderClass = hikashop_get('class.order');
		$update = new stdClass();
		$update->order_id = $order->order_id;
		$update->order_shipping_number = $trackingNumber;
		
		/**
		 * 5. ADDING A HISTORY ENTRY
		 * It's a best practice to add a note in the order history explaining
		 * that the shipping was successfully exported.
		 */
		$update->history = new stdClass();
		$update->history->history_notified = 1; // 1 to notify the customer, 0 otherwise
		$update->history->history_reason = JText::sprintf('SHIPPING_EXPORTED_WITH_TRACKING_X', $trackingNumber);
		$update->history->history_type = 'shipping';
		$update->history->history_data = 'Label URL: ' . $labelUrl;

		$orderClass->save($update);
		
		$this->writeToLog('Order #' . $order->order_number . ' successfully exported. Tracking: ' . $trackingNumber);
	}

	/**
	 * A helper for logging into the HikaShop shipping log (administrator/components/com_hikashop/upload/safe/logs/).
	 */
	public function writeToLog($data)
	{
		hikashop_writeToLog($data, $this->name);
	}
}
