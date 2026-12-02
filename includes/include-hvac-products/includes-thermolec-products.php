<?php
/* Battle Plan Web Design - Add & Remove Thermolec Products */

/*  ADD TO FUNCTIONS-SITE
if ( get_option('bp_product_upload_2026_12_24') != "completed" ) :
 	require_once get_template_directory().'/includes/include-hvac-products/includes-thermolec-products.php';
	updateOption( 'bp_product_upload_2026_12_24', 'completed', false );
endif;
*/

/* PRODUCT OVERVIEW
[product-overview type="thermolec heaters"]
*/


add_action( 'wp_loaded', 'add_thermolec_products', 10 );
function add_thermolec_products() {

	$brand = "thermolec"; // lowercase
	$productImgAlt = "Thermolec Heating Product";
	$removeImages = array('');
	$removeProducts = array('');


	$addProducts = array (


	// Heaters
	array(
			'post_title'   => 'Thermolec 20 kW Standard Electric Plenum Heater',
			'post_content' => '<span class="descriptionText">This Thermolec heater adds electric heat to the supply plenum of a compatible upflow forced-air system.</span>

			<p>The standard model delivers 20 kW at 240 V. Automatic and manual-reset high-temperature limits help protect the heater if airflow drops.</p>

			<ul>
				<li><strong>Model:</strong> T-20U-STD</li>
				<li>20 kW at 240 V</li>
				<li>Standard upflow model</li>
				<li>Add-on electric heat</li>
				<li>Automatic and manual-reset temperature limits</li>
			</ul>',
						'post_excerpt' => 'This Thermolec heater adds electric heat to the supply plenum of a compatible upflow forced-air system.',
						'post_type'    => 'products',
						'menu_order'   => 2000,
						'tax_input'    => array( 'product-brand' => 'thermolec', 'product-type' => 'plenum-heaters', 'product-class' => 'best' ),
						'meta_input'   => array( 'brochure' => 'https://s3.amazonaws.com/media.blueridgecompany.com/documents/Thermolec_Plenum%20Heater%20Booklet.pdf' ),
						'image_name'   => 'Thermolec-1.webp',
					),

		array(
			'post_title'   => 'Thermolec B-20U FFB-H 20 kW Electric Boiler',
			'post_content' => '<span class="descriptionText">The Thermolec B-20U FFB-H provides electric heat for hydronic systems such as radiant floors or compatible hot-water baseboards.</span>

			<p>A modulating control adjusts output as the load changes. Outdoor reset adjusts the water temperature based on outdoor conditions, and the dual-energy controls support compatible backup setups.</p>

			<ul>
				<li><strong>Model:</strong> B-20U FFB-H</li>
				<li>20 kW at 240 V</li>
				<li>Stainless steel heating vessel</li>
				<li>Modulating electric output</li>
				<li>Outdoor reset control</li>
				<li>Dual-energy capability</li>
			</ul>',
			'post_excerpt' => 'The Thermolec B-20U FFB-H provides electric heat for hydronic systems such as radiant floors or compatible hot-water baseboards.',
			'post_type'    => 'products',
			'menu_order'   => 2010,
			'tax_input'    => array( 'product-brand' => 'thermolec', 'product-type' => 'boilers' ),
			'meta_input'   => array( 'brochure' => 'https://www.pscia.com/ASSETS/DOCUMENTS/ITEMS/EN/boiler_manual_20version_209.pdf' ),
			'image_name'   => 'Thermolec-2.webp',
		),


	);

	require_once get_template_directory().'/includes/include-hvac-products/includes-product-uploader.php';
}
?>