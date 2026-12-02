<?php
/* Battle Plan Web Design - Add & Remove GE Products */

/*  ADD TO FUNCTIONS-SITE
if ( get_option('bp_product_upload_2026_12_24') != "completed" ) :
 	require_once get_template_directory().'/includes/include-hvac-products/includes-ge-products.php';
	updateOption( 'bp_product_upload_2026_12_24', 'completed', false );
endif;
*/

/* PRODUCT OVERVIEW
[product-overview type="ge air conditioners"]

[product-overview type="ge heat pumps"]

[product-overview type="ge furnaces"]

[product-overview type="ge water heaters"]
*/


add_action( 'wp_loaded', 'add_ge_products', 10 );
function add_ge_products() {

	$brand = "ge"; // lowercase
	$productImgAlt = "GE HVAC Product";

	$removeImages = array('');

	$removeProducts = array('');



	$addProducts = array (

	// Air Conditioners
	array(
		'post_title'   => 'GE 2-Ton 15 SEER2 Central Air Conditioner',
		'post_content' => '<span class="descriptionText">This GE single-stage outdoor unit provides central cooling for a matched ducted system in the Northern region.</span>

		<p>The 2-ton condenser uses R-454B refrigerant. The indoor coil or air handler selected for the installation determines the final system rating.</p>

		<ul>
		<li><strong>Model:</strong> NS15A24SA5</li>
		<li>2 tons nominal cooling</li>
		<li>15 SEER2 product class</li>
		<li>Single-stage cooling</li>
		<li>R-454B refrigerant</li>
		<li>North-only model</li>
		</ul>',
				'post_excerpt' => 'This GE single-stage outdoor unit provides central cooling for a matched ducted system in the Northern region.',
			'post_type'    => 'products',
			'menu_order'   => 1000,
			'tax_input'    => array( 'product-brand' => 'ge', 'product-type' => 'air-conditioners', 'product-class' => 'best' ),
			'meta_input'   => array( 'brochure' => 'https://s3-us-west-1.amazonaws.com/demo.pacesupply.com/DAMRoot/Original/138/GE_Appliances_NS15A18SA5_Specification_Sheet.pdf' ),
			'image_name'   => 'GE-AC1.webp',
		),





	// Heat Pumps
	array(
		'post_title'   => 'GE Connect 2-Ton Side-Discharge Heat Pump',
		'post_content' => '<span class="descriptionText">The GE Connect uses a variable-speed inverter to adjust heating and cooling output as your home’s needs change.</span>

		<p>The slim outdoor cabinet discharges air through the front. With the GE NAM24E1TA5 air handler, the system is rated at 17.5 SEER2 and 9.5 HSPF2.</p>

		<ul>
		<li><strong>Model:</strong> NS18H24HA5</li>
		<li>2 tons nominal capacity</li>
		<li>Side-discharge cabinet</li>
		<li>Variable-speed inverter</li>
		<li>17.5 SEER2 and 9.5 HSPF2 with NAM24E1TA5</li>
		<li>R-454B refrigerant</li>
		</ul>',
			'post_excerpt' => 'The GE Connect uses a variable-speed inverter to adjust heating and cooling output as your home’s needs change.',
			'post_type'    => 'products',
			'menu_order'   => 2000,
			'tax_input'    => array( 'product-brand' => 'ge', 'product-type' => 'heat-pumps', 'product-class' => 'best' ),
			'meta_input'   => array( 'brochure' => 'https://www.geappliancesairandwater.com/content/pdfs/25-DCS03_GE_Connect_Series_ECM_AHU_Cut_Sheet.pdf' ),
			'image_name'   => 'GE-HP1.webp',
		),






	// Furnaces
	array(
		'post_title'   => 'GE 97% AFUE Two-Stage Gas Furnace',
		'post_content' => '<span class="descriptionText">GE’s 97% AFUE furnace uses two heating stages and a variable-speed blower to keep warm air moving steadily through your home.</span>

		<p>The 70K-class model fits upflow and horizontal installations. Its 17½-inch cabinet is suited to installations where cabinet width matters.</p>

		<ul>
		<li><strong>Model:</strong> NF97U070V3BR</li>
		<li>97% AFUE</li>
		<li>Two-stage gas heat</li>
		<li>Variable-speed blower</li>
		<li>Upflow or horizontal installation</li>
		<li>33 × 17½ × 28½ in. cabinet</li>
		</ul>',
			'post_excerpt' => 'GE’s 97% AFUE furnace uses two heating stages and a variable-speed blower to keep warm air moving steadily through your home.',
			'post_type'    => 'products',
			'menu_order'   => 3000,
			'tax_input'    => array( 'product-brand' => 'ge', 'product-type' => 'furnaces', 'product-class' => 'best' ),
			'meta_input'   => array( 'brochure' => 'https://fwwebbimage.fwwebb.com/ProductInfo/limxfpqdjlkkkhro93ac.pdf' ),
			'image_name'   => 'GE-F1.webp',
		),






	// Water Heaters
	array(
		'post_title'   => 'GE Smart 50-Gallon Tall Electric Water Heater',
		'post_content' => '<span class="descriptionText">This GE electric tank water heater stores 50 gallons and includes built-in Wi-Fi for temperature adjustments, vacation schedules, and alerts through SmartHQ.</span>

		<p>Two 5,500-watt elements help the tank recover after heavy use. GE lists a 10-year limited tank and parts warranty for this model.</p>

		<ul>
		<li><strong>Model:</strong> GE50T10BLM</li>
		<li>50-gallon electric storage tank</li>
		<li>Two 5,500 W elements</li>
		<li>Built-in Wi-Fi with SmartHQ</li>
		<li>10-year limited tank and parts warranty</li>
		<li>1-year limited labor warranty</li>
		<li>0.93 energy factor as listed on the GE specification sheet</li>
		</ul>',
			'post_excerpt' => 'This GE electric tank water heater stores 50 gallons and includes built-in Wi-Fi for temperature adjustments, vacation schedules, and alerts through SmartHQ.',
			'post_type'    => 'products',
			'menu_order'   => 6000,
			'tax_input'    => array( 'product-brand' => 'ge', 'product-type' => 'water-heaters', 'product-class' => 'best' ),
			'meta_input'   => array( 'brochure' => 'https://www.geappliancesairandwater.com/content/GEA21319_ElecTank_WtrHtrs_ProdGd_FinalHQ_SinglPgs.pdf' ),
			'image_name'   => 'GE-WH1.webp',
		),


		array(
			'post_title'   => 'GE RealMAX Choice 40-Gallon Natural Gas Water Heater',
			'post_content' => '<span class="descriptionText">This GE RealMAX Choice tank water heater provides 40 gallons of storage and uses an atmospheric vent.</span>

		<p>The 40,000 BTU/h natural gas burner gives the model a first-hour delivery rating of 83 gallons. GE lists an 8-year limited parts warranty and a 1-year limited labor warranty.</p>

		<ul>
		<li><strong>Model:</strong> GG40T08BXR</li>
		<li>40-gallon tank</li>
		<li>Natural gas</li>
		<li>Atmospheric vent</li>
		<li>83-gallon first-hour rating</li>
		<li>40,000 BTU/h burner</li>
		<li>0.64 Uniform Energy Factor</li>
		</ul>',
			'post_excerpt' => 'This GE RealMAX Choice tank water heater provides 40 gallons of storage and uses an atmospheric vent.',
			'post_type'    => 'products',
			'menu_order'   => 6010,
			'tax_input'    => array( 'product-brand' => 'ge', 'product-type' => 'water-heaters', 'product-class' => 'best' ),
			'meta_input'   => array( 'brochure' => 'https://manuals.totalhomesupply.com/wp-content/uploads/manuals/GG40T08BXR-Specs.pdf' ),
			'image_name'   => 'GE-WH2.webp',
		),




	);

	require_once get_template_directory().'/includes/include-hvac-products/includes-product-uploader.php';
}
?>