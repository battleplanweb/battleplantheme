<?php
/* Battle Plan Web Design - Add & Remove Coleman Products */

/*  ADD TO FUNCTIONS-SITE
if ( get_option('bp_product_upload_2026_12_24') != "completed" ) :
 	require_once get_template_directory().'/includes/include-hvac-products/includes-coleman-products.php';
	updateOption( 'bp_product_upload_2026_12_24', 'completed', false );
endif;
*/

/* PRODUCT OVERVIEW
[product-overview type="coleman air conditioners"]

[product-overview type="coleman heat pumps"]

[product-overview type="coleman furnaces"]
*/


add_action( 'wp_loaded', 'add_coleman_products', 10 );
function add_coleman_products() {

	$brand = "coleman"; // lowercase
	$productImgAlt = "Coleman Heating & Cooling Product";

	$removeImages = array('');

	$removeProducts = array('');



	$addProducts = array (

	// Air Conditioners
	array(
			'post_title'   => 'Coleman LX XC3 2-Ton Central Air Conditioner',
			'post_content' => '<span class="descriptionText">The Coleman LX XC3 is a 2-ton outdoor condenser for straightforward, single-stage central air conditioning.</span>

		<p>Connected to a matched indoor coil or air handler, it provides whole-home cooling through ductwork. Its single-stage compressor delivers one level of cooling when the thermostat calls.</p>

		<ul>
			<li><strong>Model:</strong> XC324E2S11</li>
			<li>2 tons nominal cooling</li>
			<li>13.4 SEER2 series rating</li>
			<li>Single-stage operation</li>
			<li>R-454B refrigerant</li>
			<li>208/230 V single-phase</li>
		</ul>',
			'post_excerpt' => 'The Coleman LX XC3 is a 2-ton outdoor condenser for straightforward, single-stage central air conditioning.',
			'post_type'    => 'products',
			'menu_order'   => 1000,
			'tax_input'    => array( 'product-brand' => 'coleman', 'product-type' => 'air-conditioners', 'product-class' => 'good' ),
			'meta_input'   => array( 'brochure' => 'https://files.hvacnavigator.com/p/dx2402006c_xc3_ac_sell_sheet_co_digital.pdf' ),
			'image_name'   => 'Coleman-AC1.webp',
		),





	// Heat Pumps
	array(
			'post_title'   => 'Coleman LX XH4 3-Ton Top-Discharge Heat Pump',
			'post_content' => '<span class="descriptionText">The Coleman LX XH4 provides heating and cooling from one 3-ton outdoor unit with a top-discharge cabinet.</span>

		<p>Two compressor stages let the system run at a lower output when demand is light and increase output when the home needs more heating or cooling.</p>

		<ul>
			<li><strong>Model:</strong> XH436E2S11</li>
			<li>3 tons nominal capacity</li>
			<li>14.3 SEER2 and 7.5 HSPF2 series minimums</li>
			<li>Two-stage scroll compressor</li>
			<li>R-454B refrigerant</li>
			<li>208/230 V single-phase</li>
		</ul>',
			'post_excerpt' => 'The Coleman LX XH4 provides heating and cooling from one 3-ton outdoor unit with a top-discharge cabinet.',
			'post_type'    => 'products',
			'menu_order'   => 2000,
			'tax_input'    => array( 'product-brand' => 'coleman', 'product-type' => 'heat-pumps', 'product-class' => 'good' ),
			'meta_input'   => array( 'brochure' => 'https://s3.amazonaws.com/fam.s3.2/damprod/Original/10159/luxaire_XH4series_heatpump_spec.pdf' ),
			'image_name'   => 'Coleman-HP1.webp',
		),






	// Furnaces
	array(
		'post_title'   => 'Coleman LX 97% AFUE Two-Stage Gas Furnace',
		'post_content' => '<span class="descriptionText">The Coleman LX Z9ET is an 80,000 BTU/h-class furnace that adjusts between two stages of heating as your home needs more or less heat.</span>

		<p>The fully insulated cabinet helps reduce operating noise. The 33-inch cabinet can fit mechanical spaces with limited height.</p>

		<ul>
			<li><strong>Model:</strong> Z9ET080B12SMPS1</li>
			<li>97% AFUE</li>
			<li>Two-stage condensing gas furnace</li>
			<li>80,000 BTU/h input class</li>
			<li>Fully insulated cabinet</li>
			<li>33-inch cabinet height</li>
		</ul>',
			'post_excerpt' => 'The Coleman LX Z9ET is an 80,000 BTU/h-class furnace that adjusts between two stages of heating as your home needs more or less heat.',
			'post_type'    => 'products',
			'menu_order'   => 3000,
			'tax_input'    => array( 'product-brand' => 'coleman', 'product-type' => 'furnaces', 'product-class' => 'best' ),
			'meta_input'   => array( 'brochure' => 'https://files.hvacnavigator.com/p/dx2401001h_z9et_furnace_sell_sheet_co_digital.pdf' ),
			'image_name'   => 'Coleman-F1.webp',
		),

		array(
			'post_title'   => 'Coleman DGAX Manufactured Home Gas Furnace',
			'post_content' => '<span class="descriptionText">The Coleman DGAX provides ducted gas heat in a compact cabinet designed for manufactured homes.</span>

		<p>This downflow furnace directs heated air toward the floor duct system. Hot-surface ignition lights the burner during a call for heat.</p>

		<ul>
			<li><strong>Model:</strong> DGAX090BDTA</li>
			<li>90,000 BTU/h input class</li>
			<li>80% AFUE</li>
			<li>Single-stage gas heat</li>
			<li>Downflow configuration</li>
			<li>Louvered front panels</li>
		</ul>',
			'post_excerpt' => 'The Coleman DGAX provides ducted gas heat in a compact cabinet designed for manufactured homes.',
			'post_type'    => 'products',
			'menu_order'   => 1020,
			'tax_input'    => array( 'product-brand' => 'coleman', 'product-type' => 'furnaces', 'product-class' => 'good' ),
			'meta_input'   => array( 'brochure' => 'https://www.colemanac.com/residential-equipment/heating-and-cooling/manufactured-housing/ebe/dgax_col_ds/dgax-80-afue-gas-furnaces-for-manufactured-housing' ),
			'image_name'   => 'Coleman-F2.webp',
		),


	);

	require_once get_template_directory().'/includes/include-hvac-products/includes-product-uploader.php';
}
?>