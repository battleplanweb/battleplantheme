<?php defined( 'ABSPATH' ) || exit; /* The template for displaying archive pages for "events" post type */

bp_inline_minified_css( get_template_directory() . '/style-posts.css' );

get_header(); ?>

<div id="primary" class="site-main" role="main" aria-label="main content">

	<?php bp_before_site_main_inner(); ?>

	<div class="site-main-inner">

		<?php bp_before_the_content(); ?>

		<?php if ( have_posts() ) :
			$archiveHeadline = 'Upcoming ' . esc_html( bp_events_label() );
			$archiveIntro = bp_calendar_views( 'list' );
			$grid = "3e";
			$valign = "stretch";
			$break = "2";
			$showThumb = "true";
			$picSize = "100";
			$textSize = "100";
			$showBtn = "true";
			$btnText = "Learn More";
			$titlePos = "inside";
			$showExcerpt = "false";
			$showContent = "false";
			$showDate = "true";
			$showAuthor = "false";
			$accordion = "false";
			$addClass = "";

			if ( function_exists( 'overrideArchive' ) ) { overrideArchive( get_post_type() ); }

			// Soonest first, by each event's next date (its date blocks), not the legacy start_date meta,
			// which Site Pulse-made events may store in a different format.
			global $wp_query;
			usort( $wp_query->posts, static fn( $a, $b ) => bp_event_next_date( $a->ID ) <=> bp_event_next_date( $b->ID ) );

		// Build Archive
			while ( have_posts() ) : the_post();
				$addClass = has_term('expired', 'event-tags', get_the_ID()) ? 'event-expired' : 'event-upcoming';
				$venue = esc_attr(get_field( "venue" ));
				$location = esc_attr(get_field( "location" ));
				$venueLink = esc_url(get_field( "venue_link" ));
				$startTime = esc_attr(get_post_meta( get_the_ID(), 'start_time', true ));
				$endTime = esc_attr(get_post_meta( get_the_ID(), 'end_time', true ));
				$startDate = esc_attr(get_post_meta( get_the_ID(), 'start_date', true ));
				$endDate = esc_attr(get_post_meta( get_the_ID(), 'end_date', true ));

				// No month headings: each card carries its own date badge (month + day) on the photo.
				$next = bp_event_next_date( get_the_ID() );
				$badge = $next ? '<span class="event-date-badge" aria-hidden="true"><span class="event-date-badge-month">'.date( 'M', $next ).'</span><span class="event-date-badge-day">'.date( 'j', $next ).'</span></span>' : '';

				$classes = 'col-archive col-'.get_post_type().' col-'.get_the_ID().' '.$addClass;

				$buildArchive .= do_shortcode('[col name="'.sanitize_title(get_the_title()).'" class="'.$classes.'"]'.$badge.'[build-archive type="'.get_post_type().'" show_thumb="'.$showThumb.'" show_btn="'.$showBtn.'" btn_text="'.$btnText.'" btn_pos="'.$btnPos.'" title_pos="'.$titlePos.'" show_excerpt="'.$showExcerpt.'" show_content="'.$showContent.'" show_date="'.$showDate.'" show_author="'.$showAuthor.'" pic_size="'.$picSize.'" text_size="'.$textSize.'" accordion="'.$accordion.'" add_info="'.$buildMeta.'" no_pic="'.$noPic.'"][group]'.$buildMeta.'[/group][/col]');
			endwhile;

		// Display Archive
			$displayArchive = '<header class="archive-header">';
				$displayArchive .= '<h1 class="page-headline archive-headline '.get_post_type().'-headline">'.$archiveHeadline.'</h1>';
				$displayArchive .= '<div class="archive-description archive-intro '.get_post_type().'-intro">'.$archiveIntro.'</div>';
			$displayArchive .= '</header><!-- .archive-header-->';

			$displayArchive .= do_shortcode('[section width="inline" class="archive-content archive-'.get_post_type().'"][layout grid="'.$grid.'" valign="'.$valign.'" break="'.$break.'"]'.$buildArchive.'[/layout][/section]');

			$displayArchive .= '<footer class="archive-footer">';
				$displayArchive .= get_the_posts_pagination( array( 'mid_size' => 2, 'prev_text' => _x( '<span class="icon chevron-left" aria-hidden="true"></span>', 'Previous set of posts' ), 'next_text' => _x( '<span class="icon chevron-right" aria-hidden="true"></span>', 'Next set of posts' ), ));
			$displayArchive .= '</footer><!-- .archive-footer-->';

			echo do_shortcode($displayArchive);

		else :

			get_template_part( 'template-parts/content', 'none' );

		endif;
		?>

		<?php bp_after_the_content(); ?>

	</div><!-- .site-main-inner -->

	<?php bp_after_site_main_inner(); ?>

</div><!-- #primary .site-main -->

<?php get_footer();