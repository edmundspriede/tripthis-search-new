# TripThis Search

AJAX search plugin for TripThis travel offers. Two offer types with a pill switcher:

1. **Experiences** — CPT `experience`
2. **Packages** (hotel + flight) — CPT `packages`

Both forms filter by **country** and **city** taxonomies (multiple selections, typed suggestions) and a **to/from date range** (double calendar, future dates only). The packages form additionally has **adults / children** guest selects. Results open in a right-side full-height panel ("Rezultāti" + result counter, 5 offers at a time with "Show more").

Built on `admin-ajax.php` `nopriv` endpoints and the WordPress **Interactivity API** (requires WP 6.5+).

## Usage

Add the shortcode wherever the search should appear:

```
[tripthis_search]
```

## AJAX endpoints

| Action             | Method | Purpose                                   |
| ------------------ | ------ | ----------------------------------------- |
| `tripthis_suggest` | GET    | Country/city term suggestions while typing |
| `tripthis_search`  | POST   | Run the offer search                       |

Both are registered for `wp_ajax_` and `wp_ajax_nopriv_` and verify the `tripthis-search` nonce.

## Filters

Because the CPTs/taxonomies/meta fields are managed in JetEngine, all slugs and keys are filterable:

```php
// Offer type => post type slug (default: experience, packages).
add_filter( 'tripthis_search_post_types', fn( $types ) => $types );

// Taxonomy slug => suggestion group label (default: country, city).
add_filter( 'tripthis_search_taxonomies', fn( $taxes ) => array(
	'country' => 'Valsts',
	'city'    => 'Pilsēta',
) );

// Meta keys holding the offer availability window as Y-m-d values
// (default: start_date / finish_date). Return array() to disable date filtering.
add_filter( 'tripthis_search_date_meta_keys', fn() => array(
	'from' => 'start_date',
	'to'   => 'finish_date',
) );

// Offers with missing/empty date meta match by default (the data is sparsely
// populated). Require populated dates instead:
add_filter( 'tripthis_search_strict_dates', '__return_true' );

// Meta keys holding package guest capacity. Disabled by default — no capacity
// meta exists on packages yet. Enable once the fields exist:
add_filter( 'tripthis_search_guest_meta_keys', fn() => array(
	'adults'   => 'max_adults',
	'children' => 'max_children',
) );

// Max results loaded per search (default 50; panel shows 5 at a time).
add_filter( 'tripthis_search_max_results', fn() => 50 );

// Last-chance WP_Query args adjustment.
add_filter( 'tripthis_search_query_args', fn( $args, $type ) => $args, 10, 2 );
```

### Query semantics

- **Taxonomies:** selected country terms and city terms are combined with `OR` (an offer matches if it has *any* selected country or city).
- **Dates:** the offer's `[start_date, finish_date]` window must **overlap** the requested range; offers without date meta also match unless strict mode is enabled.
- **Guests (packages):** when guest meta keys are configured, the offer's capacity must be `>=` the requested counts.

## Files

- `tripthis-search.php` — shortcode markup, asset registration, AJAX handlers
- `assets/js/tripthis-search.js` — Interactivity API view module (`tripthis/search` store)
- `assets/css/tripthis-search.css` — styling matched to the `.search-form.st-border-radius` bar on tripthis.eu
