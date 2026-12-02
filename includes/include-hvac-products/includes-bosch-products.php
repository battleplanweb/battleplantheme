<?php
/* Battle Plan Web Design - Add & Remove Bosch Products */

/*  ADD TO FUNCTIONS-SITE
if ( get_option('bp_product_upload_2026_12_24') != "completed" ) :
 	require_once get_template_directory().'/includes/include-hvac-products/includes-bosch-products.php';
	updateOption( 'bp_product_upload_2026_12_24', 'completed', false );
endif;
*/

/* PRODUCT OVERVIEW
[product-overview type="bosch heaters"]
*/


add_action( 'wp_loaded', 'add_bosch_products', 10 );
function add_bosch_products() {

	$brand = "bosch"; // lowercase
	$productImgAlt = "Bosch Heating and Cooling Product";
	$removeImages = array('');
	$removeProducts = array('');


	$addProducts = array (


	// Ductless Mini-split
		array(
			'post_title'   => 'Bosch Climate 5000 Gen 4 18,000 BTU Multi-Zone Heat Pump',
			'post_content' => '<span class="descriptionText">This Bosch outdoor heat pump supplies ductless heating and cooling to up to three zones using compatible indoor units.</span>

		<p>The 18,000 BTU/h model works with approved indoor-unit combinations, including configurations using the 6,000 BTU/h wall-mounted head. Efficiency depends on the indoor equipment selected.</p>

		<ul>
			<li><strong>Model:</strong> BMS500-AAM018-1CSXRD</li>
			<li>18,000 BTU/h nominal outdoor class</li>
			<li>Up to three zones</li>
			<li>Inverter-driven outdoor unit</li>
			<li>R-454B refrigerant</li>
			<li>208/230 V single-phase</li>
			<li>25.1 SEER2 in the documented non-ducted AHRI 215223328 match</li>
		</ul>',
					'post_excerpt' => 'This Bosch outdoor heat pump supplies ductless heating and cooling to up to three zones using compatible indoor units.',
					'post_type'    => 'products',
					'menu_order'   => 3000,
					'tax_input'    => array( 'product-brand' => 'bosch', 'product-type' => 'mini-splits', 'product-class' => 'best' ),
					'meta_input'   => array( 'brochure' => 'https://www.bosch-homecomfort.com/us/media/country_pool/documents/engineering-submittal-sheets/ductless-minisplits/18k_multi_zone_regular_ess_en_01.2026.pdf' ),
					'image_name'   => 'Bosch-2.webp',
				),
				array(
					'post_title'   => 'Bosch Climate 5000 Gen 4 6,000 BTU Wall-Mounted Indoor Unit',
					'post_content' => '<span class="descriptionText">This compact Bosch indoor head delivers ductless heating and cooling to an individual room or zone as part of a compatible Climate 5000 system.</span>

		<p>The cabinet mounts high on a wall and uses an adjustable indoor fan to circulate conditioned air throughout the room.</p>

		<ul>
			<li><strong>Model:</strong> BMS500-AAU006-1AHWXD</li>
			<li>6,000 BTU/h nominal indoor class</li>
			<li>High-wall installation</li>
			<li>Multiple fan speeds</li>
			<li>R-454B system compatibility</li>
			<li>Requires a compatible outdoor unit</li>
		</ul>',
			'post_excerpt' => 'This compact Bosch indoor head delivers ductless heating and cooling to an individual room or zone as part of a compatible Climate 5000 system.',
			'post_type'    => 'products',
			'menu_order'   => 3010,
			'tax_input'    => array( 'product-brand' => 'bosch', 'product-type' => 'mini-splits' ),
			'meta_input'   => array( 'brochure' => 'https://www.bosch-homecomfort.com/us/media/country_pool/documents/engineering-submittal-sheets/ductless-minisplits/6k_universal_wall_idu_ess_07.2025.pdf' ),
			'image_name'   => 'Bosch-1.webp',
		),
	);

	require_once get_template_directory().'/includes/include-hvac-products/includes-product-uploader.php';
}
?>