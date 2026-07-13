/**
 * TripThis Search — Interactivity API view module.
 *
 * State shape is initialised server-side via wp_interactivity_state()
 * in tripthis-search.php. Each form ("experience" / "packages") keeps its
 * own sub-state under state.forms[type]; the current form is resolved from
 * the data-wp-context '{"type": "..."}' wrapper via the derived getter
 * state.form.
 */
import { store, getContext } from '@wordpress/interactivity';

/* ---------------------------------------------------------------- helpers */

const debounceTimers = {};
const requestSeq = {};

function pad( n ) {
	return String( n ).padStart( 2, '0' );
}

function ymd( date ) {
	return date.getFullYear() + '-' + pad( date.getMonth() + 1 ) + '-' + pad( date.getDate() );
}

function todayYmd() {
	return ymd( new Date() );
}

function fmtDisplay( iso ) {
	const [ y, m, d ] = iso.split( '-' );
	return d + '.' + m + '.' + y + '.';
}

function buildMonth( year, month, form, monthNames ) {
	const label = ( monthNames[ month ] || month + 1 ) + ' ' + year;
	const cells = [];
	const lead = ( new Date( year, month, 1 ).getDay() + 6 ) % 7; // Monday-first grid.
	const daysInMonth = new Date( year, month + 1, 0 ).getDate();
	const today = todayYmd();

	for ( let i = 0; i < lead; i++ ) {
		cells.push( {
			key: 'pad-' + year + '-' + month + '-' + i,
			day: '',
			date: '',
			empty: true,
			disabled: true,
			selected: false,
			inRange: false,
		} );
	}

	for ( let d = 1; d <= daysInMonth; d++ ) {
		const iso = year + '-' + pad( month + 1 ) + '-' + pad( d );
		cells.push( {
			key: iso,
			day: String( d ),
			date: iso,
			empty: false,
			disabled: iso < today,
			selected: iso === form.dateFrom || iso === form.dateTo,
			inRange: !! ( form.dateFrom && form.dateTo && iso > form.dateFrom && iso < form.dateTo ),
		} );
	}

	return { key: year + '-' + month, label, cells };
}

/* ------------------------------------------------------------------ store */

const { state } = store( 'tripthis/search', {
	state: {
		/** Form sub-state for the surrounding data-wp-context type. */
		get form() {
			return state.forms[ getContext().type ];
		},
		/** True when the surrounding data-wp-context tab is the active one. */
		get isTabActive() {
			return state.activeTab === getContext().tab;
		},
		/** True when the surrounding data-wp-context type matches the active tab. */
		get isFormActive() {
			return state.activeTab === getContext().type;
		},
		/** True when the data-wp-each cat option is currently selected. */
		get isCatSelected() {
			const { cat } = getContext();
			return state.form.catSelected.some( ( c ) => c.key === cat.key );
		},
		get hasCatSelection() {
			return state.form.catSelected.length > 0;
		},
		/** background-image value for the data-wp-each offer card. */
		get cardImage() {
			const { offer } = getContext();
			return offer.image ? 'url("' + offer.image + '")' : 'none';
		},
		/** True when the current data-wp-each offer has country terms. */
		get hasCountries() {
			const { offer } = getContext();
			return !! ( offer.countries && offer.countries.length );
		},
		/** True when the current data-wp-each offer has repeater date rows. */
		get hasDates() {
			const { offer } = getContext();
			return !! ( offer.dates && offer.dates.length );
		},
		/** True when the current results were produced by the experience form. */
		get isExperienceResults() {
			return state.resultsType === 'experience';
		},
		get visibleResults() {
			return state.results.slice( 0, state.visible );
		},
		get hasMore() {
			return ! state.loading && state.results.length > state.visible;
		},
		get showRightChevron() {
			return state.canScrollRight;
		},
		get showEmpty() {
			return state.searched && ! state.loading && state.results.length === 0;
		},
	},

	actions: {
		/* ------------------------------------------------------------ tabs */

		setTab() {
			state.activeTab = getContext().tab;
		},

		/* ------------------------------------------- destination + suggest */

		onQuery( event ) {
			const type = getContext().type;
			const form = state.forms[ type ];
			form.query = event.target.value;

			clearTimeout( debounceTimers[ type ] );

			const term = form.query.trim();
			if ( term.length < 2 ) {
				form.suggestions = [];
				form.showSug = false;
				form.noSug = false;
				return;
			}

			debounceTimers[ type ] = setTimeout( async () => {
				const seq = ( requestSeq[ type ] = ( requestSeq[ type ] || 0 ) + 1 );
				try {
					const url = new URL( state.ajaxUrl );
					url.searchParams.set( 'action', 'tripthis_suggest' );
					url.searchParams.set( 'nonce', state.nonce );
					url.searchParams.set( 'type', type );
					url.searchParams.set( 'term', term );

					const response = await fetch( url, { credentials: 'same-origin' } );
					const json = await response.json();

					if ( seq !== requestSeq[ type ] ) {
						return; // A newer request is in flight.
					}

					const picked = new Set( form.selected.map( ( c ) => c.key ) );
					form.suggestions = ( json?.data?.items || [] ).filter(
						( item ) => ! picked.has( item.key )
					);
					form.noSug = form.suggestions.length === 0;
					form.showSug = true;
				} catch ( e ) {
					if ( seq === requestSeq[ type ] ) {
						form.suggestions = [];
						form.showSug = false;
					}
				}
			}, 250 );
		},

		onQueryFocus() {
			const form = state.forms[ getContext().type ];
			if ( form.suggestions.length || form.noSug ) {
				form.showSug = true;
			}
			form.calOpen = false;
			form.catOpen = false;
		},

		pickSug() {
			const { type, sug } = getContext();
			const form = state.forms[ type ];
			if ( ! form.selected.some( ( c ) => c.key === sug.key ) ) {
				form.selected.push( { key: sug.key, id: sug.id, tax: sug.tax, name: sug.name } );
			}
			form.query = '';
			form.suggestions = [];
			form.showSug = false;
			form.noSug = false;
		},

		removeChip() {
			const { type, chip } = getContext();
			const form = state.forms[ type ];
			form.selected = form.selected.filter( ( c ) => c.key !== chip.key );
		},

		/* ------------------------------------------------------ categories */

		toggleCats() {
			const form = state.forms[ getContext().type ];
			form.catOpen = ! form.catOpen;
			form.showSug = false;
			form.calOpen = false;
		},

		toggleCat() {
			const { type, cat } = getContext();
			const form = state.forms[ type ];
			if ( form.catSelected.some( ( c ) => c.key === cat.key ) ) {
				form.catSelected = form.catSelected.filter( ( c ) => c.key !== cat.key );
			} else {
				form.catSelected.push( { key: cat.key, id: cat.id, tax: cat.tax, name: cat.name } );
			}
		},

		removeCat( event ) {
			// The chip lives inside the dropdown trigger — don't toggle it.
			event.stopPropagation();
			const { type, chip } = getContext();
			const form = state.forms[ type ];
			form.catSelected = form.catSelected.filter( ( c ) => c.key !== chip.key );
		},

		/* -------------------------------------------------------- calendar */

		toggleCal() {
			const form = state.forms[ getContext().type ];
			form.calOpen = ! form.calOpen;
			form.showSug = false;
			form.catOpen = false;
		},

		prevMonth() {
			const form = state.forms[ getContext().type ];
			if ( form.prevDisabled ) {
				return;
			}
			form.calBase.m -= 1;
			if ( form.calBase.m < 0 ) {
				form.calBase.m = 11;
				form.calBase.y -= 1;
			}
			rebuildCalendar( form );
		},

		nextMonth() {
			const form = state.forms[ getContext().type ];
			form.calBase.m += 1;
			if ( form.calBase.m > 11 ) {
				form.calBase.m = 0;
				form.calBase.y += 1;
			}
			rebuildCalendar( form );
		},

		pickDay() {
			const { type, cell } = getContext();
			if ( cell.empty || cell.disabled ) {
				return;
			}
			const form = state.forms[ type ];

			if ( ! form.dateFrom || ( form.dateFrom && form.dateTo ) || cell.date < form.dateFrom ) {
				// Start a new range.
				form.dateFrom = cell.date;
				form.dateTo = '';
			} else {
				form.dateTo = cell.date;
				form.calOpen = false;
			}

			updateDateLabel( form );
			rebuildCalendar( form );
		},

		/* ------------------------------------------------ calendar presets */

		quickThisMonth() {
			const form = state.forms[ getContext().type ];
			const now = new Date();
			// From today (past days are unavailable) to the end of this month.
			applyQuickRange(
				form,
				now,
				new Date( now.getFullYear(), now.getMonth() + 1, 0 )
			);
		},

		quickNextMonth() {
			const form = state.forms[ getContext().type ];
			const now = new Date();
			applyQuickRange(
				form,
				new Date( now.getFullYear(), now.getMonth() + 1, 1 ),
				new Date( now.getFullYear(), now.getMonth() + 2, 0 )
			);
		},

		quickWeekend() {
			const form = state.forms[ getContext().type ];
			const now = new Date();
			// Upcoming Saturday → Sunday (today if it is already Saturday).
			const toSat = ( 6 - now.getDay() + 7 ) % 7;
			const sat = new Date( now.getFullYear(), now.getMonth(), now.getDate() + toSat );
			const sun = new Date( sat.getFullYear(), sat.getMonth(), sat.getDate() + 1 );
			applyQuickRange( form, sat, sun );
		},

		/* ---------------------------------------------------------- guests */

		setAdults( event ) {
			state.forms[ getContext().type ].adults = parseInt( event.target.value, 10 ) || 1;
		},

		setChildren( event ) {
			state.forms[ getContext().type ].children = parseInt( event.target.value, 10 ) || 0;
		},

		/* ---------------------------------------------------------- search */

		async submit() {
			const type = getContext().type;
			const form = state.forms[ type ];

			form.showSug = false;
			form.calOpen = false;
			form.catOpen = false;

			state.loading = true;
			state.searched = false;
			state.resultsOpen = true;
			state.resultsType = type;
			state.visible = 5;
			state.results = [];
			state.total = 0;

			try {
				const body = new FormData();
				body.append( 'action', 'tripthis_search' );
				body.append( 'nonce', state.nonce );
				body.append( 'type', type );
				form.selected.concat( form.catSelected ).forEach( ( chip ) => {
					body.append( 'terms[' + chip.tax + '][]', chip.id );
				} );
				body.append( 'date_from', form.dateFrom );
				body.append( 'date_to', form.dateTo );
				if ( type === 'packages' ) {
					body.append( 'adults', form.adults );
					body.append( 'children', form.children );
				}

				const response = await fetch( state.ajaxUrl, {
					method: 'POST',
					body,
					credentials: 'same-origin',
				} );
				const json = await response.json();

				if ( json && json.success ) {
					state.results = json.data.items || [];
					state.total = json.data.total || 0;
				}
			} catch ( e ) {
				state.results = [];
				state.total = 0;
			}

			state.loading = false;
			state.searched = true;

			// Reset the card scroller and recompute chevron visibility.
			state.canScrollLeft = false;
			state.canScrollRight = false;
			setTimeout( () => {
				const el = trackEl();
				if ( el ) {
					el.scrollLeft = 0;
					updateScrollFlags( el );
				}
			}, 80 );
		},

		/* --------------------------------------------------------- results */

		closeResults() {
			state.resultsOpen = false;
		},

		onResultsScroll( event ) {
			updateScrollFlags( event.target );
		},

		scrollResultsLeft() {
			const el = trackEl();
			if ( el ) {
				animateScroll( el, -2 * cardStride( el ) );
			}
		},

		scrollResultsRight() {
			const el = trackEl();
			if ( el ) {
				animateScroll( el, 2 * cardStride( el ) );
			}
		},

		/** "Rādīt vēl" card: reveal the next batch of already-fetched results. */
		loadMore() {
			state.visible += 5;
			const el = trackEl();
			if ( el ) {
				// Recompute chevron flags once the new cards have rendered.
				setTimeout( () => updateScrollFlags( el ), 80 );
			}
		},

		openOffer() {
			const { offer } = getContext();
			if ( offer && offer.url ) {
				window.open( offer.url, '_blank', 'noopener' );
			}
		},

		/* ---------------------------------------------------------- global */

		onDocClick( event ) {
			if ( event.target.closest( '.tts-field-dest' ) === null ) {
				closeAll( 'showSug' );
			}
			if ( event.target.closest( '.tts-field-dates' ) === null ) {
				closeAll( 'calOpen' );
			}
			if ( event.target.closest( '.tts-field-cats' ) === null ) {
				closeAll( 'catOpen' );
			}
		},

		onKeydown( event ) {
			if ( event.key === 'Escape' ) {
				closeAll( 'showSug' );
				closeAll( 'calOpen' );
				closeAll( 'catOpen' );
				state.resultsOpen = false;
			}
		},
	},

	callbacks: {
		init() {
			const now = new Date();
			Object.keys( state.forms ).forEach( ( type ) => {
				const form = state.forms[ type ];
				form.calBase = { y: now.getFullYear(), m: now.getMonth() };
				updateDateLabel( form );
				rebuildCalendar( form );
			} );

			const track = trackEl();
			if ( track ) {
				setupDragScroll( track );
			}
		},
	},
} );

/* ---------------------------------------------------- state-bound helpers */

function rebuildCalendar( form ) {
	const { y, m } = form.calBase;
	const months = state.i18n.months;
	const nextY = m === 11 ? y + 1 : y;
	const nextM = ( m + 1 ) % 12;
	form.months = [ buildMonth( y, m, form, months ), buildMonth( nextY, nextM, form, months ) ];

	const now = new Date();
	form.prevDisabled = y === now.getFullYear() && m === now.getMonth();
}

/**
 * Apply a calendar preset: set the range, jump the visible months to the
 * start date, refresh the label/grid and close the dropdown.
 */
function applyQuickRange( form, fromDate, toDate ) {
	form.dateFrom = ymd( fromDate );
	form.dateTo = ymd( toDate );
	form.calBase = { y: fromDate.getFullYear(), m: fromDate.getMonth() };
	updateDateLabel( form );
	rebuildCalendar( form );
	form.calOpen = false;
}

function updateDateLabel( form ) {
	if ( ! form.dateFrom ) {
		form.dateLabel = state.i18n.datesPlaceholder;
	} else if ( ! form.dateTo ) {
		form.dateLabel = fmtDisplay( form.dateFrom ) + ' – …';
	} else {
		form.dateLabel = fmtDisplay( form.dateFrom ) + ' – ' + fmtDisplay( form.dateTo );
	}
}

function updateScrollFlags( el ) {
	state.canScrollLeft = el.scrollLeft > 2;
	state.canScrollRight = el.scrollLeft + el.clientWidth < el.scrollWidth - 2;
}

/**
 * The real results track — distinct from the skeleton row, which shares the
 * .tts-results-scroll class and precedes it in the DOM.
 */
function trackEl() {
	return document.querySelector( '.tts-results-scroll:not(.tts-skel-row)' );
}

/** Horizontal distance from one card to the next (card width + gap). */
function cardStride( el ) {
	const cards = el.querySelectorAll( '.tts-card' );
	if ( cards.length >= 2 ) {
		const stride = cards[ 1 ].offsetLeft - cards[ 0 ].offsetLeft;
		if ( stride > 0 ) {
			return stride;
		}
	}
	if ( cards.length >= 1 ) {
		return cards[ 0 ].offsetWidth + 16; // Fallback: width + flex gap.
	}
	return Math.round( el.clientWidth * 0.9 );
}

/**
 * Pointer drag-to-scroll ("swiper") for mouse users; touch/pen keep native
 * momentum scrolling. A drag past a small threshold swallows the trailing
 * click so cards don't open when you finish a swipe.
 */
function setupDragScroll( el ) {
	let down = false;
	let startX = 0;
	let startLeft = 0;
	let moved = false;

	el.addEventListener( 'pointerdown', ( e ) => {
		if ( e.pointerType !== 'mouse' ) {
			return;
		}
		down = true;
		moved = false;
		startX = e.clientX;
		startLeft = el.scrollLeft;
		el.setPointerCapture( e.pointerId );
		el.classList.add( 'is-dragging' );
	} );

	el.addEventListener( 'pointermove', ( e ) => {
		if ( ! down ) {
			return;
		}
		const dx = e.clientX - startX;
		if ( Math.abs( dx ) > 3 ) {
			moved = true;
		}
		el.scrollLeft = startLeft - dx;
		updateScrollFlags( el );
	} );

	const end = () => {
		down = false;
		el.classList.remove( 'is-dragging' );
	};
	el.addEventListener( 'pointerup', end );
	el.addEventListener( 'pointercancel', end );

	el.addEventListener(
		'click',
		( e ) => {
			if ( moved ) {
				e.preventDefault();
				e.stopPropagation();
				moved = false;
			}
		},
		true
	);
}

/**
 * rAF-driven horizontal scroll: native smooth scrolling proved unreliable
 * inside the re-rendering interactive region, so animate manually and keep
 * the chevron flags in sync every frame.
 */
function animateScroll( el, delta ) {
	const start = el.scrollLeft;
	const max = el.scrollWidth - el.clientWidth;
	const target = Math.max( 0, Math.min( max, start + delta ) );
	const duration = 350;
	const t0 = performance.now();

	function step( now ) {
		const p = Math.min( 1, ( now - t0 ) / duration );
		const eased = 1 - Math.pow( 1 - p, 3 );
		el.scrollLeft = start + ( target - start ) * eased;
		updateScrollFlags( el );
		if ( p < 1 ) {
			requestAnimationFrame( step );
		}
	}

	requestAnimationFrame( step );
}

function closeAll( prop ) {
	Object.keys( state.forms ).forEach( ( type ) => {
		state.forms[ type ][ prop ] = false;
	} );
}
