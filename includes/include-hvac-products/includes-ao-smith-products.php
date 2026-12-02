<?php
/* Battle Plan Web Design - Add & Remove A. O. Smith Products */

/*  ADD TO FUNCTIONS-SITE
if ( get_option('bp_product_upload_2026_12_24') != "completed" ) :
 	require_once get_template_directory().'/includes/include-hvac-products/includes-ao-smith-products.php';
	updateOption( 'bp_product_upload_2026_12_24', 'completed', false );
endif;
*/

/* PRODUCT OVERVIEW
[product-overview type="ao-smith heaters"]
*/


add_action( 'wp_loaded', 'add_ao_smith_products', 10 );
function add_ao_smith_products() {

	$brand = "ao-smith"; // lowercase
	$productImgAlt = "A. O. Smith Water Heaters";
	$removeImages = array('');
	$removeProducts = array('');


	$addProducts = array (


	// Water Heaters
	array(
			'post_title'   => 'A. O. Smith ProLine 50-Gallon Electric Water Heater',
			'post_content' => '<span class="descriptionText">The A. O. Smith ProLine ENT-50 is a 50-gallon-class electric tank water heater for residential hot water.</span>

		<p>The manufacturer’s 130-series literature lists a 62-gallon first-hour rating. A. O. Smith lists a six-year limited warranty on the tank.</p>

		<ul>
			<li><strong>Model:</strong> ENT-50</li>
			<li>50 gallons nominal</li>
			<li>4,500 W electric rating</li>
			<li>0.92 Uniform Energy Factor</li>
			<li>62-gallon first-hour rating</li>
			<li>6-year limited tank warranty</li>
		</ul>',
					'post_excerpt' => 'The A. O. Smith ProLine ENT-50 is a 50-gallon-class electric tank water heater for residential hot water.',
					'post_type'    => 'products',
					'menu_order'   => 9000,
					'tax_input'    => array( 'product-brand' => 'ao-smith', 'product-type' => 'water-heaters', 'product-class' => 'good' ),
					'meta_input'   => array( 'brochure' => 'https://www.hotwater.com/product-literature/AOS2064.html' ),
					'image_name'   => 'AO-Smith-WH-1.webp',
				),
				array(
					'post_title'   => 'A. O. Smith ProLine 50-Gallon Natural Gas Water Heater',
					'post_content' => '<span class="descriptionText">The A. O. Smith ProLine GCR-50 is an atmospheric-vent natural gas tank water heater with 50 gallons of nominal capacity.</span>

		<p>The 40,000 BTU/h natural gas burner heats water for everyday household use. The tank carries a six-year limited warranty.</p>

		<ul>
			<li><strong>Model:</strong> GCR-50</li>
			<li>50 gallons nominal</li>
			<li>Natural gas</li>
			<li>Atmospheric vent</li>
			<li>40,000 BTU/h input</li>
			<li>0.62 Uniform Energy Factor</li>
			<li>6-year limited tank warranty</li>
		</ul>',
			'post_excerpt' => 'The A. O. Smith ProLine GCR-50 is an atmospheric-vent natural gas tank water heater with 50 gallons of nominal capacity.',
			'post_type'    => 'products',
			'menu_order'   => 9010,
			'tax_input'    => array( 'product-brand' => 'ao-smith', 'product-type' => 'water-heaters', 'product-class' => 'good' ),
			'meta_input'   => array( 'brochure' => 'https://assets.aosmith.com/damroot/Original/10001/AOSAA80000.pdf' ),
			'image_name'   => 'AO-Smith-WH-2.webp',
		),
	);

	require_once get_template_directory().'/includes/include-hvac-products/includes-product-uploader.php';
}
?>