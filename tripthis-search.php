<?php
/**
 * Plugin Name:       TripThis Search
 * Description:       AJAX search for TripThis travel offers (experiences & packages) built on admin-ajax nopriv endpoints and the WordPress Interactivity API. Use the [tripthis_search] shortcode, optionally with a `types` attribute to pick which CPT forms to show, e.g. [tripthis_search types="experience,hotel,offers"].
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            TripThis
 * License:           GPL-2.0-or-later
 * Text Domain:       tripthis-search
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TripThis_Search {

	const VERSION   = '1.0.0';
	const NS        = 'tripthis/search';
	const NONCE_KEY = 'tripthis-search';

	/**
	 * @var TripThis_Search|null
	 */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', array( $this, 'register_assets' ) );
		add_shortcode( 'tripthis_search', array( $this, 'render_shortcode' ) );

		add_action( 'wp_ajax_tripthis_suggest', array( $this, 'ajax_suggest' ) );
		add_action( 'wp_ajax_nopriv_tripthis_suggest', array( $this, 'ajax_suggest' ) );
		add_action( 'wp_ajax_tripthis_search', array( $this, 'ajax_search' ) );
		add_action( 'wp_ajax_nopriv_tripthis_search', array( $this, 'ajax_search' ) );

		// Keep the English `other_langs` term meta in sync with the term slug,
		// and backfill existing terms once (so English searches match, LV site).
		foreach ( array_keys( $this->get_taxonomies() ) as $destination_tax ) {
			add_action( "created_{$destination_tax}", array( $this, 'sync_term_other_langs' ) );
			add_action( "edited_{$destination_tax}", array( $this, 'sync_term_other_langs' ) );
		}
		add_action( 'admin_init', array( $this, 'maybe_backfill_other_langs' ) );

		/*
		 * Enqueue before wp_head when the page will render the shortcode.
		 * When wp_is_block_theme() is true the import map is printed in
		 * wp_head, so enqueueing from the shortcode (mid-content) is too late
		 * for the browser to resolve `@wordpress/interactivity`.
		 */
		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue_assets' ) );
	}

	/* -------------------------------------------------------------------------
	 * Config (all filterable so slugs/meta keys can be adapted without edits)
	 * ---------------------------------------------------------------------- */

	/**
	 * Offer type => post type slug map.
	 */
	public function get_post_types() {
		return apply_filters(
			'tripthis_search_post_types',
			array(
				'experience' => 'experience',
				'packages'   => 'packages',
				'hotel'      => 'hotel',
				'latvija'    => 'offers',
				'jaunumi'    => 'post',
			)
		);
	}

	/**
	 * Tab label for each offer type. This is also the canonical, ordered list
	 * of types the shortcode knows how to render; a `types` shortcode attribute
	 * may only pick from these keys. Filterable so labels/order can be adapted
	 * (add a matching entry to `tripthis_search_post_types` for new types).
	 */
	public function get_type_labels() {
		return apply_filters(
			'tripthis_search_type_labels',
			array(
				'experience' => __( 'AKTĪVIE CEĻOJUMI', 'tripthis-search' ),
				'packages'   => __( 'ATPŪTAS CEĻOJUMI', 'tripthis-search' ),
				'hotel'      => __( 'VIESNĪCAS', 'tripthis-search' ),
				'latvija'    => __( 'LATVIJA', 'tripthis-search' ),
				'jaunumi'    => __( 'JAUNUMI', 'tripthis-search' ),
			)
		);
	}

	/**
	 * The types shown when the shortcode is used without a `types` attribute.
	 * Kept to the original four for backward compatibility — `hotel` is opt-in.
	 */
	public function get_default_types() {
		return apply_filters(
			'tripthis_search_default_types',
			array( 'experience', 'packages', 'latvija', 'jaunumi' )
		);
	}

	/**
	 * Types that render the guests selector (adults / children).
	 */
	public function type_has_guests( $type ) {
		return in_array( $type, (array) apply_filters( 'tripthis_search_guest_types', array( 'packages' ) ), true );
	}

	/**
	 * Types that render the date-range picker. All but "jaunumi" (news) by default.
	 */
	public function type_has_dates( $type ) {
		$without = (array) apply_filters( 'tripthis_search_dateless_types', array( 'jaunumi' ) );
		return ! in_array( $type, $without, true );
	}

	/**
	 * Resolve the ordered list of types to render from the shortcode's `types`
	 * attribute. Accepts comma-separated keys and a few friendly aliases
	 * (package, hotels, offers, posts). Unknown/duplicate entries are dropped;
	 * an empty or fully-invalid value falls back to the default set.
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return array Ordered list of valid type keys.
	 */
	private function resolve_types( $atts ) {
		$atts = shortcode_atts( array( 'types' => '' ), (array) $atts, 'tripthis_search' );

		$requested = array_filter( array_map( 'trim', explode( ',', (string) $atts['types'] ) ) );
		if ( empty( $requested ) ) {
			return $this->get_default_types();
		}

		$labels  = $this->get_type_labels();
		$aliases = apply_filters(
			'tripthis_search_type_aliases',
			array(
				'experience'  => 'experience',
				'experiences' => 'experience',
				'package'     => 'packages',
				'packages'    => 'packages',
				'hotel'       => 'hotel',
				'hotels'      => 'hotel',
				'offers'      => 'latvija',
				'offer'       => 'latvija',
				'latvija'     => 'latvija',
				'post'        => 'jaunumi',
				'posts'       => 'jaunumi',
				'news'        => 'jaunumi',
				'jaunumi'     => 'jaunumi',
			)
		);

		$selected = array();
		foreach ( $requested as $raw ) {
			$key = strtolower( $raw );
			if ( isset( $aliases[ $key ] ) ) {
				$key = $aliases[ $key ];
			}
			if ( isset( $labels[ $key ] ) && ! in_array( $key, $selected, true ) ) {
				$selected[] = $key;
			}
		}

		return $selected ? $selected : $this->get_default_types();
	}

	/**
	 * Taxonomy slug => human label map used for destination suggestions.
	 */
	public function get_taxonomies() {
		return apply_filters(
			'tripthis_search_taxonomies',
			array(
				'country' => __( 'Valsts', 'tripthis-search' ),
				'city'    => __( 'Pilsēta', 'tripthis-search' ),
			)
		);
	}

	/**
	 * Offer type => taxonomy used for its category pill selector.
	 * Only types listed here render the category field.
	 */
	public function get_category_taxonomies() {
		return apply_filters(
			'tripthis_search_category_taxonomies',
			array(
				'latvija' => 'offer-category',
				'jaunumi' => 'category',
			)
		);
	}

	/**
	 * The category taxonomy for one offer type, or '' if it has none.
	 *
	 * @param string $type Offer type key.
	 * @return string Taxonomy slug.
	 */
	public function get_category_taxonomy( $type ) {
		$map = $this->get_category_taxonomies();
		return isset( $map[ $type ] ) ? $map[ $type ] : '';
	}

	/**
	 * Offer type => array( taxonomy => term slug ) always applied to the query.
	 * Used to scope "jaunumi" to the news category regardless of pill choices.
	 */
	public function get_base_terms() {
		return apply_filters(
			'tripthis_search_base_terms',
			array(
				'jaunumi' => array( 'category' => 'jaunumi' ),
			)
		);
	}

	/**
	 * Category terms for one type's pill dropdown, preformatted for the client.
	 * No search here: the lists are small. The type's base term (e.g. the
	 * "jaunumi" category itself) is excluded so it isn't offered as a filter.
	 *
	 * @param string $type Offer type key.
	 * @return array
	 */
	private function get_category_options( $type ) {
		$taxonomy = $this->get_category_taxonomy( $type );
		if ( ! $taxonomy ) {
			return array();
		}

		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			)
		);

		$base       = $this->get_base_terms();
		$base_slug  = isset( $base[ $type ][ $taxonomy ] ) ? $base[ $type ][ $taxonomy ] : '';

		$items = array();
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $t ) {
				if ( $base_slug && $t->slug === $base_slug ) {
					continue; // The always-applied base category is not a pill.
				}
				$items[] = array(
					'key'  => $t->taxonomy . '-' . $t->term_id,
					'id'   => $t->term_id,
					'tax'  => $t->taxonomy,
					'name' => $t->name,
				);
			}
		}

		/**
		 * Filter the category pill options for a type.
		 *
		 * @param array  $items Pill option rows.
		 * @param string $type  Offer type key.
		 */
		return apply_filters( 'tripthis_search_category_options', $items, $type );
	}

	/**
	 * Meta keys holding the offer availability dates (Y-m-d).
	 * Return an empty array from the filter to disable date filtering.
	 *
	 * By default offers with missing/empty date meta still match (the data
	 * is sparsely populated); return true from `tripthis_search_strict_dates`
	 * to require populated dates.
	 */
	public function get_date_meta_keys() {
		return apply_filters(
			'tripthis_search_date_meta_keys',
			array(
				'from' => 'start_date',
				'to'   => 'finish_date',
			)
		);
	}

	/**
	 * Offer type => ACF-style price repeater config. When a type is listed
	 * here, its date search targets the repeater's start subfield (matched in
	 * PHP, since repeater rows use dynamic meta keys) and cards list every row.
	 *
	 * @param string $type Offer type key.
	 * @return array|null { field, start, end } or null.
	 */
	public function get_price_repeater( $type ) {
		$map = apply_filters(
			'tripthis_search_price_repeater',
			array(
				'experience' => array(
					'field' => 'prices',
					'start' => 'datestart_',
					'end'   => 'dateend_',
				),
			)
		);

		return isset( $map[ $type ] ) ? $map[ $type ] : null;
	}

	/**
	 * Meta keys holding guest capacity for packages.
	 * Disabled by default (no capacity meta exists on packages yet) —
	 * return e.g. array( 'adults' => 'max_adults', 'children' => 'max_children' )
	 * from the filter to enable guest filtering.
	 */
	public function get_guest_meta_keys() {
		return apply_filters( 'tripthis_search_guest_meta_keys', array() );
	}

	/* -------------------------------------------------------------------------
	 * Assets
	 * ---------------------------------------------------------------------- */

	public function register_assets() {
		wp_register_style(
			'tripthis-search',
			plugins_url( 'assets/css/tripthis-search.css', __FILE__ ),
			array(),
			self::VERSION
		);

		wp_register_script_module(
			'tripthis-search-view',
			plugins_url( 'assets/js/tripthis-search.js', __FILE__ ),
			array( '@wordpress/interactivity' ),
			self::VERSION
		);
	}

	/**
	 * Early (pre-wp_head) enqueue when the current request will render the
	 * shortcode — in post content or inside Elementor widget data.
	 */
	public function maybe_enqueue_assets() {
		$enqueue = false;

		if ( is_singular() ) {
			$post = get_post();
			if ( $post && has_shortcode( (string) $post->post_content, 'tripthis_search' ) ) {
				$enqueue = true;
			} elseif ( $post ) {
				$elementor_data = get_post_meta( $post->ID, '_elementor_data', true );
				if ( is_string( $elementor_data ) && false !== strpos( $elementor_data, 'tripthis_search' ) ) {
					$enqueue = true;
				}
			}
		}

		/**
		 * Force-enqueue on pages where the shortcode can't be detected
		 * (e.g. theme-builder templates rendering it outside post content).
		 *
		 * @param bool $enqueue Whether the search assets will be enqueued.
		 */
		if ( apply_filters( 'tripthis_search_should_enqueue', $enqueue ) ) {
			$this->enqueue_assets();
		}
	}

	private function enqueue_assets() {
		wp_enqueue_style( 'tripthis-search' );
		wp_enqueue_script_module( 'tripthis-search-view' );
	}

	/**
	 * Seed the Interactivity API state for the rendered forms. Called from the
	 * shortcode (which knows the selected types) so `forms`/`activeTab` match
	 * exactly the pills and forms present in the DOM.
	 *
	 * @param array $types Ordered list of type keys being rendered.
	 */
	private function init_state( $types ) {
		$types = array_values( array_filter( (array) $types ) );
		if ( empty( $types ) ) {
			$types = $this->get_default_types();
		}

		$months = array(
			__( 'Janvāris', 'tripthis-search' ),
			__( 'Februāris', 'tripthis-search' ),
			__( 'Marts', 'tripthis-search' ),
			__( 'Aprīlis', 'tripthis-search' ),
			__( 'Maijs', 'tripthis-search' ),
			__( 'Jūnijs', 'tripthis-search' ),
			__( 'Jūlijs', 'tripthis-search' ),
			__( 'Augusts', 'tripthis-search' ),
			__( 'Septembris', 'tripthis-search' ),
			__( 'Oktobris', 'tripthis-search' ),
			__( 'Novembris', 'tripthis-search' ),
			__( 'Decembris', 'tripthis-search' ),
		);

		$forms = array();
		foreach ( $types as $type ) {
			$forms[ $type ] = array_merge(
				$this->form_defaults(),
				array( 'cats' => $this->get_category_options( $type ) )
			);
		}

		wp_interactivity_state(
			self::NS,
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( self::NONCE_KEY ),
				'activeTab'  => $types[0],
				'resultsType' => '',
				'results'    => array(),
				'total'      => 0,
				'visible'    => 5,
				'loading'    => false,
				'searched'   => false,
				'resultsOpen' => false,
				'canScrollLeft'  => false,
				'canScrollRight' => false,
				'forms'      => $forms,
				'i18n'       => array(
					'datesPlaceholder' => __( 'Izvēlieties datumus', 'tripthis-search' ),
					'months'           => $months,
				),
			)
		);
	}

	private function form_defaults() {
		return array(
			'query'        => '',
			'suggestions'  => array(),
			'showSug'      => false,
			'noSug'        => false,
			'selected'     => array(),
			'dateFrom'     => '',
			'dateTo'       => '',
			'dateLabel'    => __( 'Izvēlieties datumus', 'tripthis-search' ),
			'calOpen'      => false,
			'cats'         => array(),
			'catSelected'  => array(),
			'catOpen'      => false,
			'months'       => array(),
			'prevDisabled' => true,
			'adults'       => 2,
			'children'     => 0,
		);
	}

	/* -------------------------------------------------------------------------
	 * Markup
	 * ---------------------------------------------------------------------- */

	public function render_shortcode( $atts = array() ) {
		$types  = $this->resolve_types( $atts );
		$labels = $this->get_type_labels();

		$this->enqueue_assets();
		$this->init_state( $types );

		ob_start();
		?>
		<div
			class="tts-search"
			data-wp-interactive="<?php echo esc_attr( self::NS ); ?>"
			data-wp-init="callbacks.init"
			data-wp-on-document--click="actions.onDocClick"
			data-wp-on-document--keydown="actions.onKeydown"
		>
			<?php if ( count( $types ) > 1 ) : ?>
			<div class="tts-pills" role="tablist" aria-label="<?php esc_attr_e( 'Piedāvājuma veids', 'tripthis-search' ); ?>">
				<?php foreach ( $types as $i => $type ) : ?>
					<button
						type="button" role="tab" class="tts-pill<?php echo 0 === $i ? ' is-active' : ''; ?>"
						data-wp-context='<?php echo esc_attr( wp_json_encode( array( 'tab' => $type ) ) ); ?>'
						data-wp-class--is-active="state.isTabActive"
						data-wp-bind--aria-selected="state.isTabActive"
						data-wp-on--click="actions.setTab"
					><?php echo esc_html( isset( $labels[ $type ] ) ? $labels[ $type ] : $type ); ?></button>
				<?php endforeach; ?>
			</div>
			<?php endif; ?>

			<?php foreach ( $types as $i => $type ) : ?>
				<?php $this->render_form( $type, $this->type_has_guests( $type ), 0 === $i ); ?>
			<?php endforeach; ?>

			<?php $this->render_results_popup(); ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * One search form for an offer type.
	 *
	 * @param string $type        Offer type key.
	 * @param bool   $with_guests Whether to render the guests selector.
	 * @param bool   $active      Whether this is the initially visible form.
	 */
	private function render_form( $type, $with_guests, $active = false ) {
		$hidden     = ! $active;
		$with_cats  = ( '' !== $this->get_category_taxonomy( $type ) );
		$with_dates = $this->type_has_dates( $type );
		?>
		<div
			class="tts-form-wrap tts-form-<?php echo esc_attr( $type ); ?>"
			data-wp-context='{"type":"<?php echo esc_attr( $type ); ?>"}'
			data-wp-bind--hidden="!state.isFormActive"
			<?php echo $hidden ? 'hidden' : ''; ?>
		>
			<div class="search-form st-border-radius tts-bar">
				<div class="tts-bar-inner">

					<div class="tts-field tts-field-dest">
						<div class="tts-field-body">
							<label><span class="tts-field-icon tts-icon-location" aria-hidden="true"></span><?php esc_html_e( 'Galamērķis', 'tripthis-search' ); ?></label>
							<div class="tts-chips">
								<template data-wp-each--chip="state.form.selected" data-wp-each-key="context.chip.key">
									<span class="tts-chip">
										<span data-wp-text="context.chip.name"></span>
										<button type="button" class="tts-chip-x" data-wp-on--click="actions.removeChip" aria-label="<?php esc_attr_e( 'Noņemt', 'tripthis-search' ); ?>"><i class="eicon-close" aria-hidden="true"></i></button>
									</span>
								</template>
								<input
									type="text" autocomplete="off"
									placeholder="<?php esc_attr_e( 'Kur jūs dodaties?', 'tripthis-search' ); ?>"
									data-wp-bind--value="state.form.query"
									data-wp-on--input="actions.onQuery"
									data-wp-on--focus="actions.onQueryFocus"
								>
							</div>
						</div>
						<div class="tts-suggest" hidden data-wp-bind--hidden="!state.form.showSug">
							<ul>
								<template data-wp-each--sug="state.form.suggestions" data-wp-each-key="context.sug.key">
									<li>
										<button type="button" data-wp-on--click="actions.pickSug">
											<span class="tts-sug-main">
												<img class="tts-flag tts-sug-flag" alt="" hidden data-wp-bind--hidden="!context.sug.flag" data-wp-bind--src="context.sug.flag" data-wp-bind--alt="context.sug.name">
												<span class="tts-sug-name" data-wp-text="context.sug.name"></span>
											</span>
											<em class="tts-sug-tax" data-wp-text="context.sug.taxLabel"></em>
										</button>
									</li>
								</template>
							</ul>
							<p class="tts-suggest-empty" hidden data-wp-bind--hidden="!state.form.noSug"><?php esc_html_e( 'Nekas netika atrasts', 'tripthis-search' ); ?></p>
						</div>
					</div>

					<?php if ( $with_cats ) : ?>
						<div class="tts-field tts-field-cats">
							<div class="tts-field-body">
								<label><span class="tts-field-icon tts-icon-tag" aria-hidden="true"></span><?php esc_html_e( 'Kategorija', 'tripthis-search' ); ?></label>
								<div class="tts-chips tts-cat-trigger" data-wp-on--click="actions.toggleCats">
									<template data-wp-each--chip="state.form.catSelected" data-wp-each-key="context.chip.key">
										<span class="tts-chip">
											<span data-wp-text="context.chip.name"></span>
											<button type="button" class="tts-chip-x" data-wp-on--click="actions.removeCat" aria-label="<?php esc_attr_e( 'Noņemt', 'tripthis-search' ); ?>"><i class="eicon-close" aria-hidden="true"></i></button>
										</span>
									</template>
									<span class="tts-cat-placeholder" data-wp-bind--hidden="state.hasCatSelection"><?php esc_html_e( 'Visas kategorijas', 'tripthis-search' ); ?></span>
								</div>
							</div>
							<div class="tts-cat-menu" hidden data-wp-bind--hidden="!state.form.catOpen">
								<template data-wp-each--cat="state.form.cats" data-wp-each-key="context.cat.key">
									<button
										type="button" class="tts-cat-option"
										data-wp-class--is-selected="state.isCatSelected"
										data-wp-bind--aria-pressed="state.isCatSelected"
										data-wp-on--click="actions.toggleCat"
										data-wp-text="context.cat.name"
									></button>
								</template>
							</div>
						</div>
					<?php endif; ?>

					<?php if ( $with_dates ) : ?>
					<div class="tts-field tts-field-dates">
						<div class="tts-field-body">
							<label><span class="tts-field-icon tts-icon-calendar" aria-hidden="true"></span><?php esc_html_e( 'Datumi', 'tripthis-search' ); ?></label>
							<button type="button" class="tts-date-display" data-wp-on--click="actions.toggleCal">
								<span data-wp-text="state.form.dateLabel"><?php esc_html_e( 'Izvēlies datumus', 'tripthis-search' ); ?></span>
							</button>
						</div>
						<div class="tts-cal" hidden data-wp-bind--hidden="!state.form.calOpen">
							<div class="tts-cal-nav">
								<button type="button" class="tts-cal-prev" data-wp-on--click="actions.prevMonth" data-wp-bind--disabled="state.form.prevDisabled" aria-label="<?php esc_attr_e( 'Iepriekšējais mēnesis', 'tripthis-search' ); ?>"><i class="eicon-angle-left" aria-hidden="true"></i></button>
								<button type="button" class="tts-cal-next" data-wp-on--click="actions.nextMonth" aria-label="<?php esc_attr_e( 'Nākamais mēnesis', 'tripthis-search' ); ?>"><i class="eicon-angle-right" aria-hidden="true"></i></button>
							</div>
							<div class="tts-cal-months">
								<template data-wp-each--month="state.form.months" data-wp-each-key="context.month.key">
									<div class="tts-cal-month">
										<div class="tts-cal-title" data-wp-text="context.month.label"></div>
										<div class="tts-cal-week">
											<span>P</span><span>O</span><span>T</span><span>C</span><span>P</span><span>S</span><span>Sv</span>
										</div>
										<div class="tts-cal-grid">
											<template data-wp-each--cell="context.month.cells" data-wp-each-key="context.cell.key">
												<button
													type="button" class="tts-cal-day"
													data-wp-class--is-empty="context.cell.empty"
													data-wp-class--is-selected="context.cell.selected"
													data-wp-class--in-range="context.cell.inRange"
													data-wp-bind--disabled="context.cell.disabled"
													data-wp-on--click="actions.pickDay"
													data-wp-text="context.cell.day"
												></button>
											</template>
										</div>
									</div>
								</template>
							</div>
							<div class="tts-cal-quick">
								<button type="button" class="tts-cal-quick-btn" data-wp-on--click="actions.quickThisMonth"><?php esc_html_e( 'Šomēnes', 'tripthis-search' ); ?></button>
								<button type="button" class="tts-cal-quick-btn" data-wp-on--click="actions.quickNextMonth"><?php esc_html_e( 'Nākošais mēnesis', 'tripthis-search' ); ?></button>
								<button type="button" class="tts-cal-quick-btn" data-wp-on--click="actions.quickWeekend"><?php esc_html_e( 'Nedēļas nogale', 'tripthis-search' ); ?></button>
							</div>
						</div>
					</div>

					<?php endif; ?>

					<?php if ( $with_guests ) : ?>
						<div class="tts-field tts-field-guests">
							<div class="tts-field-body">
								<label><span class="tts-field-icon tts-icon-guests" aria-hidden="true"></span><?php esc_html_e( 'Viesi', 'tripthis-search' ); ?></label>
								<div class="tts-guests">
									<span class="tts-guest-group">
										<span class="tts-guest-label"><?php esc_html_e( 'Pieaugušie', 'tripthis-search' ); ?></span>
										<select data-wp-on--change="actions.setAdults" data-wp-bind--value="state.form.adults">
											<?php for ( $i = 1; $i <= 8; $i++ ) : ?>
												<option value="<?php echo esc_attr( $i ); ?>" <?php selected( 2, $i ); ?>><?php echo esc_html( $i ); ?></option>
											<?php endfor; ?>
										</select>
									</span>
									<span class="tts-guest-group">
										<span class="tts-guest-label"><?php esc_html_e( 'Bērni', 'tripthis-search' ); ?></span>
										<select data-wp-on--change="actions.setChildren" data-wp-bind--value="state.form.children">
											<?php for ( $i = 0; $i <= 8; $i++ ) : ?>
												<option value="<?php echo esc_attr( $i ); ?>"><?php echo esc_html( $i ); ?></option>
											<?php endfor; ?>
										</select>
									</span>
								</div>
							</div>
						</div>
					<?php endif; ?>

					<button type="button" class="tts-submit btn-search" data-wp-class--is-loading="state.loading" data-wp-on--click="actions.submit">
						<span><?php esc_html_e( 'Meklēt', 'tripthis-search' ); ?></span>
					</button>

				</div>
			</div>
		</div>
		<?php
	}

	private function render_results_popup() {
		?>
		<aside class="tts-results" data-wp-class--is-open="state.resultsOpen" data-wp-bind--aria-hidden="!state.resultsOpen" aria-label="<?php esc_attr_e( 'Meklēšanas rezultāti', 'tripthis-search' ); ?>">
			<div class="tts-results-head">
				<h2 class="tts-results-title">
					<?php esc_html_e( 'Rezultāti', 'tripthis-search' ); ?>
					<span class="tts-count" data-wp-text="state.total">0</span>
				</h2>
				<button type="button" class="tts-close" data-wp-on--click="actions.closeResults" aria-label="<?php esc_attr_e( 'Aizvērt', 'tripthis-search' ); ?>"><i class="eicon-close" aria-hidden="true"></i></button>
			</div>
			<div class="tts-results-body" data-wp-bind--aria-busy="state.loading">
				<p class="tts-empty" hidden data-wp-bind--hidden="!state.showEmpty"><?php esc_html_e( 'Nekas netika atrasts. Mēģiniet mainīt meklēšanas kritērijus.', 'tripthis-search' ); ?></p>
				<div class="tts-results-scroll tts-skel-row" hidden data-wp-bind--hidden="!state.loading" aria-hidden="true">
					<?php for ( $i = 0; $i < 4; $i++ ) : ?>
						<article class="tts-card tts-skel">
							<div class="tts-card-img tts-shimmer"></div>
							<div class="tts-card-body">
								<div class="tts-skel-lines">
									<span class="tts-skel-line tts-shimmer"></span>
									<span class="tts-skel-line tts-shimmer"></span>
								</div>
								<span class="tts-skel-btn tts-shimmer"></span>
							</div>
						</article>
					<?php endfor; ?>
				</div>
				<div class="tts-results-scroll" data-wp-bind--hidden="state.loading" data-wp-on--scroll="actions.onResultsScroll">
					<template data-wp-each--offer="state.visibleResults" data-wp-each-key="context.offer.id">
						<article class="tts-card" data-wp-class--tts-card-experience="state.isExperienceResults">
							<div
								class="tts-card-img" role="img"
								data-wp-style--background-image="state.cardImage"
								data-wp-bind--aria-label="context.offer.title"
                                                                >
                                                            <span class="tts-card-price" hidden data-wp-bind--hidden="!context.offer.price"><?php esc_html_e( 'Sākot no', 'tripthis-search' ); ?> <span data-wp-text="context.offer.price"></span><span class="tts-price-cur">&euro;</span></span>
                                                            <button type="button" class="tts-details" data-wp-on--click="actions.openOffer"><?php esc_html_e( 'Atvērt...', 'tripthis-search' ); ?></button>

                                                        </div>
							<div class="tts-card-body">
								<h3 class="tts-card-title" data-wp-text="context.offer.title"></h3>
								<div class="tts-card-countries" data-wp-bind--hidden="!state.hasCountries">
									<template data-wp-each--country="context.offer.countries" data-wp-each-key="context.country.key">
										<img class="tts-flag" alt="" loading="lazy" data-wp-bind--src="context.country.flag" data-wp-bind--alt="context.country.name" data-wp-bind--title="context.country.name">
									</template>
								</div>
								<ul class="tts-card-dates" data-wp-bind--hidden="!state.hasDates">
									<template data-wp-each--dt="context.offer.dates" data-wp-each-key="context.dt.key">
										<li class="tts-date-item">
											<span data-wp-text="context.dt.label"></span>
											<span class="tts-date-star" hidden data-wp-bind--hidden="!context.dt.matched" aria-hidden="true">*</span>
										</li>
									</template>
								</ul>
								</div>
						</article>
					</template>
					<article class="tts-card tts-card-more" hidden data-wp-bind--hidden="!state.hasMore">
						<button type="button" class="tts-more-btn" data-wp-on--click="actions.loadMore">
							<span class="tts-more-circle"><i class="eicon-plus" aria-hidden="true"></i></span>
							<span><?php esc_html_e( 'Rādīt vēl', 'tripthis-search' ); ?></span>
						</button>
					</article>
				</div>
				<button type="button" class="tts-scroll-btn tts-scroll-left" hidden data-wp-bind--hidden="!state.canScrollLeft" data-wp-on--click="actions.scrollResultsLeft" aria-label="<?php esc_attr_e( 'Ritināt pa kreisi', 'tripthis-search' ); ?>"><i class="eicon-chevron-left" aria-hidden="true"></i></button>
				<button type="button" class="tts-scroll-btn tts-scroll-right" hidden data-wp-bind--hidden="!state.showRightChevron" data-wp-on--click="actions.scrollResultsRight" aria-label="<?php esc_attr_e( 'Ritināt pa labi', 'tripthis-search' ); ?>"><i class="eicon-chevron-right" aria-hidden="true"></i></button>
			</div>
		</aside>
		<?php
	}

	/* -------------------------------------------------------------------------
	 * AJAX: taxonomy suggestions
	 * ---------------------------------------------------------------------- */

	public function ajax_suggest() {
		check_ajax_referer( self::NONCE_KEY, 'nonce' );

		$term = isset( $_GET['term'] ) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : '';

		if ( mb_strlen( $term ) < 2 ) {
			wp_send_json_success( array( 'items' => array() ) );
		}

		$taxonomies = $this->get_taxonomies();
		$common     = array(
			'taxonomy'   => array_keys( $taxonomies ),
			'hide_empty' => true,
			'number'     => 10,
			'orderby'    => 'count',
			'order'      => 'DESC',
		);

		// Match the Latvian term name OR the English `other_langs` meta, so the
		// Latvian-language taxonomy is searchable by English name too. Term
		// queries can't OR a name search with a meta search, so run both and
		// merge unique results.
		$by_name = get_terms( array_merge( $common, array( 'name__like' => $term ) ) );
		$by_meta = get_terms(
			array_merge(
				$common,
				array(
					'meta_query' => array(
						array(
							'key'     => $this->get_other_langs_key(),
							'value'   => $term,
							'compare' => 'LIKE',
						),
					),
				)
			)
		);

		$merged = array();
		foreach ( array( $by_name, $by_meta ) as $set ) {
			if ( is_wp_error( $set ) ) {
				continue;
			}
			foreach ( $set as $t ) {
				$merged[ $t->term_id ] = $t;
			}
		}
		$merged = array_slice( $merged, 0, 10, true );

		$flag_key = apply_filters( 'tripthis_search_flag_meta_key', 'country_flag' );

		$items = array();
		foreach ( $merged as $t ) {
			$items[] = array(
				'key'      => $t->taxonomy . '-' . $t->term_id,
				'id'       => $t->term_id,
				'tax'      => $t->taxonomy,
				'taxLabel' => isset( $taxonomies[ $t->taxonomy ] ) ? $taxonomies[ $t->taxonomy ] : $t->taxonomy,
				'name'     => $t->name,
				'flag'     => $this->flag_src( get_term_meta( $t->term_id, $flag_key, true ) ),
			);
		}

		wp_send_json_success( array( 'items' => $items ) );
	}

	/* -------------------------------------------------------------------------
	 * AJAX: search
	 * ---------------------------------------------------------------------- */

	public function ajax_search() {
		check_ajax_referer( self::NONCE_KEY, 'nonce' );

		$post_types = $this->get_post_types();
		$type       = isset( $_POST['type'] ) ? sanitize_key( $_POST['type'] ) : '';

		if ( ! isset( $post_types[ $type ] ) ) {
			wp_send_json_error( array( 'message' => 'Invalid offer type.' ), 400 );
		}

		$args = array(
			'post_type'      => $post_types[ $type ],
			'post_status'    => 'publish',
			'posts_per_page' => (int) apply_filters( 'tripthis_search_max_results', 50 ),
			'fields'         => 'ids',
		);

		// --- Taxonomy filter: destinations (country / city) are OR'd between
		// groups; the category selection is AND'd against them.
		$taxonomies   = $this->get_taxonomies();
		$category_tax = $this->get_category_taxonomy( $type );
		$terms_in     = isset( $_POST['terms'] ) && is_array( $_POST['terms'] ) ? wp_unslash( $_POST['terms'] ) : array();
		$dest_query   = array();
		$cat_clause   = null;

		foreach ( $terms_in as $tax => $ids ) {
			$tax    = sanitize_key( $tax );
			$is_cat = ( $tax === $category_tax );
			if ( ( ! $is_cat && ! isset( $taxonomies[ $tax ] ) ) || ! is_array( $ids ) ) {
				continue;
			}
			$ids = array_filter( array_map( 'absint', $ids ) );
			if ( ! $ids ) {
				continue;
			}
			$clause = array(
				'taxonomy' => $tax,
				'field'    => 'term_id',
				'terms'    => $ids,
			);
			if ( $is_cat ) {
				$cat_clause = $clause;
			} else {
				$dest_query[] = $clause;
			}
		}

		$tax_query = array();
		if ( count( $dest_query ) > 1 ) {
			$dest_query['relation'] = 'OR';
			$tax_query[]            = $dest_query;
		} elseif ( $dest_query ) {
			$tax_query[] = $dest_query[0];
		}
		if ( $cat_clause ) {
			$tax_query[] = $cat_clause;
		}

		// Always-applied base terms (e.g. scope "jaunumi" to the news category).
		$base_terms = $this->get_base_terms();
		if ( isset( $base_terms[ $type ] ) && is_array( $base_terms[ $type ] ) ) {
			foreach ( $base_terms[ $type ] as $base_tax => $base_slug ) {
				$tax_query[] = array(
					'taxonomy' => sanitize_key( $base_tax ),
					'field'    => 'slug',
					'terms'    => (array) $base_slug,
				);
			}
		}

		if ( $tax_query ) {
			if ( count( $tax_query ) > 1 ) {
				$tax_query['relation'] = 'AND';
			}
			$args['tax_query'] = $tax_query;
		}

		// --- Date filter: offer availability window must overlap the requested range.
		$meta_query = array();
		$date_keys  = $this->get_date_meta_keys();
		$date_from  = $this->sanitize_date( isset( $_POST['date_from'] ) ? wp_unslash( $_POST['date_from'] ) : '' );
		$date_to    = $this->sanitize_date( isset( $_POST['date_to'] ) ? wp_unslash( $_POST['date_to'] ) : '' );
		$repeater   = $this->get_price_repeater( $type );

		// Repeater types match dates in PHP (see below), not via meta_query.
		if ( ! $repeater && $date_keys && ! empty( $date_keys['from'] ) && ! empty( $date_keys['to'] ) && ( $date_from || $date_to ) ) {
			$strict = (bool) apply_filters( 'tripthis_search_strict_dates', false );

			if ( $date_from && $date_to ) {
				// Offer availability window must overlap the requested range.
				$meta_query[] = $this->date_clause( $date_keys['from'], $date_to, '<=', $strict );
				$meta_query[] = $this->date_clause( $date_keys['to'], $date_from, '>=', $strict );
			} elseif ( $date_from ) {
				$meta_query[] = $this->date_clause( $date_keys['to'], $date_from, '>=', $strict );
			} else {
				$meta_query[] = $this->date_clause( $date_keys['from'], $date_to, '<=', $strict );
			}
		}

		// --- Guest capacity filter (packages only).
		if ( 'packages' === $type ) {
			$guest_keys = $this->get_guest_meta_keys();
			$adults     = isset( $_POST['adults'] ) ? absint( $_POST['adults'] ) : 0;
			$children   = isset( $_POST['children'] ) ? absint( $_POST['children'] ) : 0;

			if ( $guest_keys && ! empty( $guest_keys['adults'] ) && $adults > 0 ) {
				$meta_query[] = array(
					'key'     => $guest_keys['adults'],
					'value'   => $adults,
					'compare' => '>=',
					'type'    => 'NUMERIC',
				);
			}
			if ( $guest_keys && ! empty( $guest_keys['children'] ) && $children > 0 ) {
				$meta_query[] = array(
					'key'     => $guest_keys['children'],
					'value'   => $children,
					'compare' => '>=',
					'type'    => 'NUMERIC',
				);
			}
		}

		if ( $meta_query ) {
			if ( count( $meta_query ) > 1 ) {
				$meta_query['relation'] = 'AND';
			}
			$args['meta_query'] = $meta_query;
		}

		/**
		 * Final chance to adjust the query (e.g. different date storage, ordering).
		 *
		 * @param array  $args WP_Query args.
		 * @param string $type Offer type key (experience|packages).
		 */
		$args = apply_filters( 'tripthis_search_query_args', $args, $type );

		$query = new WP_Query( $args );

		$items     = array();
		$price_key = apply_filters( 'tripthis_search_price_meta_key', 'price_-_starting_at' );
		$total     = (int) $query->found_posts;
		foreach ( $query->posts as $post_id ) {
			$item = array(
				'id'        => (int) $post_id,
				// Decode entities: titles are rendered via textContent client-side.
				'title'     => html_entity_decode( get_the_title( $post_id ), ENT_QUOTES, 'UTF-8' ),
				'url'       => get_permalink( $post_id ),
				'image'     => get_the_post_thumbnail_url( $post_id, 'medium_large' ) ?: '',
				'countries' => $this->get_post_countries( $post_id ),
				'price'     => (string) get_post_meta( $post_id, $price_key, true ),
				'dates'     => array(),
			);

			if ( $repeater ) {
				$rows = $this->get_repeater_dates( $post_id, $repeater, $date_from, $date_to );

				// Require at least one upcoming departure date.
				if ( empty( $rows['list'] ) ) {
					$total--;
					continue;
				}
				// A date search keeps only posts with at least one matching row.
				if ( ( $date_from || $date_to ) && ! $rows['matched'] ) {
					$total--;
					continue;
				}
				$item['dates'] = $rows['list'];
			}

			$items[] = $item;
		}

		wp_send_json_success(
			array(
				'total' => max( 0, $total ),
				'items' => $items,
			)
		);
	}

	/**
	 * Country terms of a post, each with a round-flag image resolved from the
	 * `flag` term meta (an attachment ID or a direct URL). A post may belong
	 * to several countries.
	 *
	 * @param int $post_id Post ID.
	 * @return array List of { key, name, flag } rows.
	 */
	private function get_post_countries( $post_id ) {
		$taxonomy = $this->get_country_taxonomy();
		$flag_key = apply_filters( 'tripthis_search_flag_meta_key', 'country_flag' );

		$terms = get_the_terms( $post_id, $taxonomy );
		if ( ! is_array( $terms ) ) {
			return array();
		}

		$out = array();
		foreach ( $terms as $t ) {
			$out[] = array(
				'key'  => $t->term_id,
				'name' => $t->name,
				'flag' => $this->flag_src( get_term_meta( $t->term_id, $flag_key, true ) ),
			);
		}

		return $out;
	}

	/* -------------------------------------------------------------------------
	 * Country English names (other_langs)
	 * ---------------------------------------------------------------------- */

	/**
	 * The country taxonomy slug (also used for destination flags).
	 */
	public function get_country_taxonomy() {
		return apply_filters( 'tripthis_search_country_taxonomy', 'country' );
	}

	/**
	 * Term meta key holding the English (and any other-language) names used to
	 * make the Latvian-language taxonomy searchable by English name.
	 */
	public function get_other_langs_key() {
		return apply_filters( 'tripthis_search_other_langs_meta_key', 'other_langs' );
	}

	/**
	 * Derive an English country name from its slug ("united-states" → "United
	 * States"). Country slugs on this site are the English names.
	 *
	 * @param string $slug Term slug.
	 * @return string
	 */
	private function english_from_slug( $slug ) {
		$slug = (string) $slug;
		return '' === $slug ? '' : ucwords( str_replace( '-', ' ', $slug ) );
	}

	/**
	 * Store the English name in the `other_langs` meta when a destination term
	 * (country / city) is created or edited.
	 *
	 * @param int $term_id Term ID.
	 */
	public function sync_term_other_langs( $term_id ) {
		$term = get_term( $term_id );
		if ( ! $term || is_wp_error( $term ) ) {
			return;
		}
		$english = $this->english_from_slug( $term->slug );
		if ( '' !== $english ) {
			update_term_meta( $term_id, $this->get_other_langs_key(), $english );
		}
	}

	/**
	 * Populate `other_langs` for destination terms (country / city) from their
	 * slug — the slugs are the English names.
	 *
	 * @param bool $force Overwrite terms that already have a value.
	 * @return int Number of terms updated.
	 */
	public function backfill_other_langs( $force = false ) {
		$key   = $this->get_other_langs_key();
		$terms = get_terms(
			array(
				'taxonomy'   => array_keys( $this->get_taxonomies() ),
				'hide_empty' => false,
			)
		);
		if ( is_wp_error( $terms ) ) {
			return 0;
		}

		$updated = 0;
		foreach ( $terms as $t ) {
			if ( ! $force && '' !== (string) get_term_meta( $t->term_id, $key, true ) ) {
				continue;
			}
			$english = $this->english_from_slug( $t->slug );
			if ( '' !== $english ) {
				update_term_meta( $t->term_id, $key, $english );
				$updated++;
			}
		}
		return $updated;
	}

	/**
	 * One-time backfill of `other_langs`, guarded by an option so it runs once
	 * (on the first admin request after activation/update).
	 */
	public function maybe_backfill_other_langs() {
		if ( get_option( 'tripthis_other_langs_backfilled_v2' ) ) {
			return;
		}
		$this->backfill_other_langs();
		update_option( 'tripthis_other_langs_backfilled_v2', 1 );
	}

	/**
	 * Turn the base64 `flag` term meta into an <img>-ready src. Accepts a full
	 * data URI (used as-is) or bare base64 (mime sniffed from the decoded bytes).
	 *
	 * @param mixed $raw Term meta value.
	 * @return string Data URI, or '' when unusable.
	 */
	private function flag_src( $raw ) {
		$raw = is_string( $raw ) ? trim( $raw ) : '';
		if ( '' === $raw ) {
			return '';
		}
		if ( 0 === strpos( $raw, 'data:' ) ) {
			return $raw;
		}

		$binary = base64_decode( $raw, true );
		if ( false === $binary || '' === $binary ) {
			return '';
		}

		$mime = 'image/png';
		if ( 0 === strncmp( $binary, "\xFF\xD8", 2 ) ) {
			$mime = 'image/jpeg';
		} elseif ( 0 === strncmp( $binary, 'GIF8', 4 ) ) {
			$mime = 'image/gif';
		} elseif ( 0 === strncmp( $binary, 'RIFF', 4 ) && false !== strpos( substr( $binary, 0, 16 ), 'WEBP' ) ) {
			$mime = 'image/webp';
		} elseif ( false !== strpos( substr( $binary, 0, 256 ), '<svg' ) || 0 === strncmp( $binary, '<?xml', 5 ) ) {
			$mime = 'image/svg+xml';
		}

		return 'data:' . $mime . ';base64,' . $raw;
	}

	/**
	 * Read a post's price-repeater rows, sorted by start date ascending, and
	 * flag those whose start date falls inside the requested search range.
	 *
	 * @param int    $post_id   Post ID.
	 * @param array  $repeater  { field, start, end } config.
	 * @param string $date_from Y-m-d or '' (search range start).
	 * @param string $date_to   Y-m-d or '' (search range end).
	 * @return array { list: [ { key, label, matched } ], matched: bool }
	 */
	private function get_repeater_dates( $post_id, $repeater, $date_from, $date_to ) {
		// The repeater is stored as a serialized array of rows (keyed item-0,
		// item-1, …), each holding the start/end subfields as UNIX timestamps.
		$raw   = get_post_meta( $post_id, $repeater['field'], true );
		$today = current_time( 'Y-m-d' );
		$rows  = array();

		if ( is_array( $raw ) ) {
			foreach ( $raw as $row ) {
				if ( ! is_array( $row ) || ! isset( $row[ $repeater['start'] ] ) ) {
					continue;
				}
				$start = $this->normalize_date( $row[ $repeater['start'] ] );
				if ( ! $start || $start < $today ) {
					continue; // Skip departures in the past.
				}
				$rows[] = array(
					'start' => $start,
					'end'   => isset( $row[ $repeater['end'] ] ) ? $this->normalize_date( $row[ $repeater['end'] ] ) : '',
				);
			}
		}

		// Lowest start date first.
		usort(
			$rows,
			static function ( $a, $b ) {
				return strcmp( $a['start'], $b['start'] );
			}
		);

		$has_search = ( $date_from || $date_to );
		$any_match  = false;
		$list       = array();

		foreach ( $rows as $idx => $r ) {
			$matched = false;
			if ( $has_search ) {
				$ok_from   = $date_from ? ( $r['start'] >= $date_from ) : true;
				$ok_to     = $date_to ? ( $r['start'] <= $date_to ) : true;
				$matched   = ( $ok_from && $ok_to );
				$any_match = $any_match || $matched;
			}

			$label = $this->fmt_display( $r['start'] );
			if ( $r['end'] ) {
				$label .= ' – ' . $this->fmt_display( $r['end'] );
			}

			$list[] = array(
				'key'     => $idx . '-' . $r['start'],
				'label'   => $label,
				'matched' => $matched,
			);
		}

		return array(
			'list'    => $list,
			'matched' => $any_match,
		);
	}

	/**
	 * Normalise a stored date (Y-m-d, Ymd, or anything strtotime understands)
	 * to Y-m-d, or '' when it can't be parsed.
	 *
	 * @param mixed $value Raw meta value.
	 * @return string
	 */
	private function normalize_date( $value ) {
		// UNIX timestamp (int, or a numeric string of 9+ digits — an 8-digit
		// value is an Ymd date, not a timestamp).
		if ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) && strlen( $value ) >= 9 ) ) {
			return gmdate( 'Y-m-d', (int) $value );
		}

		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return $value;
		}
		if ( preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $value, $m ) ) {
			return $m[1] . '-' . $m[2] . '-' . $m[3];
		}
		$ts = strtotime( $value );
		return $ts ? gmdate( 'Y-m-d', $ts ) : '';
	}

	/**
	 * Format a Y-m-d date as d.m.Y. (matches the JS date labels).
	 *
	 * @param string $ymd Y-m-d date.
	 * @return string
	 */
	private function fmt_display( $ymd ) {
		$p = explode( '-', $ymd );
		return 3 === count( $p ) ? $p[2] . '.' . $p[1] . '.' . $p[0] . '.' : $ymd;
	}

	/**
	 * Build one date meta comparison. In non-strict mode, posts whose date
	 * meta is missing or empty also match (date data is sparsely populated).
	 *
	 * @param string $key     Meta key.
	 * @param string $value   Y-m-d comparison value.
	 * @param string $compare '<=' or '>='.
	 * @param bool   $strict  Require populated date meta.
	 * @return array meta_query clause.
	 */
	private function date_clause( $key, $value, $compare, $strict ) {
		$comparison = array(
			'key'     => $key,
			'value'   => $value,
			'compare' => $compare,
			'type'    => 'DATE',
		);

		if ( $strict ) {
			return $comparison;
		}

		return array(
			'relation' => 'OR',
			$comparison,
			array(
				'key'     => $key,
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => $key,
				'value'   => '',
				'compare' => '=',
			),
		);
	}

	/**
	 * @param string $value Raw date input.
	 * @return string Y-m-d or empty string.
	 */
	private function sanitize_date( $value ) {
		$value = sanitize_text_field( $value );
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : '';
	}
}

TripThis_Search::instance();
