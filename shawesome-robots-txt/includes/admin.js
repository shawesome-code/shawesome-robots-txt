/**
 * shawesome robots.txt – script of the plugin page.
 *
 * - Example rules button in the editor.
 * - Status: check sites with an outdated status, and on request, then their sitemaps (shared queue, c.parallel at a time).
 * - Overview: filter by status, search, file override rows, notice.
 * - FAQ: open the question named in the URL hash.
 * - Forms with a save bar: unsaved changes, discard, leave warning.
 * - Editor: preview after save, live view, summaries of the options and open option groups.
 */
( function ( c ) {
	'use strict';

	var all = function ( selector, root ) {
		return [].slice.call( ( root || document ).querySelectorAll( selector ) );
	};

	// Example rules: data-shrt-insert="replace" asks before replacing, "append" adds at the end.
	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( '[data-shrt-insert]' );
		if ( ! button ) {
			return;
		}
		var field = document.getElementById( button.getAttribute( 'aria-controls' ) ),
			value = field.value.replace( /\s+$/, '' ),
			text = button.getAttribute( 'data-text' );

		if ( 'replace' === button.getAttribute( 'data-shrt-insert' ) ) {
			if ( value && ! window.confirm( button.getAttribute( 'data-confirm' ) ) ) {
				return;
			}
			field.value = text;
		} else {
			field.value = value ? value + '\n\n' + text : text;
		}
		field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		field.focus();
	} );

	// Buttons that ask before their form is sent (data-shrt-confirm holds the question).
	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( '[data-shrt-confirm]' );
		if ( button && ! window.confirm( button.getAttribute( 'data-shrt-confirm' ) ) ) {
			e.preventDefault();
		}
	} );

	// Read-only rules while an override file exists: tabs for the file and the database rules.
	document.addEventListener( 'click', function ( e ) {
		var tab = e.target.closest( '[data-shrt-tab]' ),
			card = tab && tab.closest( '.shrt-card' );
		if ( ! card ) {
			return;
		}
		all( '[data-shrt-tab]', card ).forEach( function ( other ) {
			other.setAttribute( 'aria-pressed', other === tab ? 'true' : 'false' );
		} );
		all( '[data-shrt-panel]', card ).forEach( function ( panel ) {
			panel.hidden = panel.getAttribute( 'data-shrt-panel' ) !== tab.getAttribute( 'data-shrt-tab' );
		} );
	} );

	// Overview: counts and visibility of the rows.
	var filter = 'all',
		search = document.getElementById( 'shrt-search' );

	function applyFilter() {
		var query = search ? search.value.trim().toLowerCase() : '',
			shown = 0,
			counts = { all: 0, error: 0, warn: 0, ok: 0 };

		all( '.shrt-site' ).forEach( function ( row ) {
			var level = row.getAttribute( 'data-level' ),
				match = ( 'all' === filter || level === filter ) && -1 !== row.getAttribute( 'data-search' ).toLowerCase().indexOf( query );
			counts.all++;
			counts[ level ]++;
			row.hidden = ! match;
			shown += match ? 1 : 0;
		} );
		all( '[data-shrt-count]' ).forEach( function ( count ) {
			count.textContent = counts[ count.getAttribute( 'data-shrt-count' ) ];
		} );
		all( '.shrt-empty' ).forEach( function ( empty ) {
			empty.hidden = shown > 0;
		} );
	}

	document.addEventListener( 'click', function ( e ) {
		var chip = e.target.closest( '[data-shrt-filter]' ),
			toggle = e.target.closest( '.shrt-site__actions [aria-controls]' ),
			dismiss = e.target.closest( '[data-shrt-dismiss]' );

		if ( chip ) {
			filter = chip.getAttribute( 'data-shrt-filter' );
			all( '[data-shrt-filter]' ).forEach( function ( other ) {
				other.setAttribute( 'aria-pressed', other === chip ? 'true' : 'false' );
			} );
			applyFilter();
		}
		if ( toggle ) {
			var target = document.getElementById( toggle.getAttribute( 'aria-controls' ) ),
				open = 'true' !== toggle.getAttribute( 'aria-expanded' );
			toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			target.hidden = ! open;
		}
		if ( dismiss ) {
			var body = new FormData();
			body.append( 'action', 'shawesome_robots_txt_dismiss' );
			body.append( '_ajax_nonce', c.dismiss );
			fetch( c.url, { method: 'POST', body: body, credentials: 'same-origin' } );
			dismiss.closest( '.shrt-notice' ).remove();
		}
	} );

	if ( search ) {
		search.addEventListener( 'input', applyFilter );
	}

	// Status: three requests at a time. If the server gets no response from the host this page is
	// open on, loopback requests are blocked: the rest is skipped and reported once. Other sites
	// that cannot be reached (e.g. a domain that does not resolve) do not stop the check.
	var stopped = false,
		notice = null;

	function stop( element ) {
		var text = document.createElement( 'p' );
		stopped = true;
		if ( notice ) {
			notice.remove();
		}
		notice = document.createElement( 'div' );
		notice.className = 'notice notice-error inline';
		text.textContent = c.labels.loopback;
		notice.appendChild( text );
		( document.querySelector( '.shrt-table-wrap' ) || element ).before( notice );
	}

	// One job checks a site or the next sitemap of a site.
	function check( job ) {
		var element = job.element,
			body = new FormData();
		body.append( 'action', job.sitemap ? 'shawesome_robots_txt_sitemap' : 'shawesome_robots_txt_scan' );
		body.append( '_ajax_nonce', c.nonce );
		body.append( 'site_id', element.getAttribute( 'data-shrt-status' ) );
		body.append( 'format', element.getAttribute( 'data-format' ) || 'lines' );
		if ( job.fresh ) {
			body.append( 'fresh', '1' );
		}
		if ( ! job.sitemap ) {
			element.textContent = c.scanning;
		}
		element.setAttribute( 'aria-busy', 'true' );

		// Sitemap checks run in the background: requests the user starts go first.
		return fetch( c.url, { method: 'POST', body: body, credentials: 'same-origin', priority: job.sitemap ? 'low' : 'auto' } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					throw new Error();
				}
				element.innerHTML = json.data.html; // Escaped on the server.
				if ( ! job.sitemap ) {
					element.dispatchEvent( new CustomEvent( 'shrt:live', { bubbles: true, detail: json.data.live } ) );
				}
				var row = element.closest( '.shrt-site' );
				if ( row ) {
					row.className = 'shrt-site is-' + json.data.level;
					row.setAttribute( 'data-level', json.data.level );
					applyFilter();
				}
				return json.data;
			} )
			.catch( function () {
				element.textContent = c.failed;
			} )
			.then( function ( result ) {
				element.removeAttribute( 'aria-busy' );
				return result;
			} );
	}

	// Shared queue for site and sitemap checks, at most c.parallel at the same time. The
	// sitemaps of a site are queued one after another, so a site never has two requests
	// running (they write the same stored status).
	var queue = [],
		active = 0;

	function pump() {
		while ( active < c.parallel && queue.length && ! stopped ) {
			start( queue.shift() );
		}
	}

	function start( job ) {
		active++;
		check( job ).then( function ( result ) {
			active--;
			if ( result && result.unreachable && ! stopped && queue.length && job.element.getAttribute( 'data-host' ) === window.location.hostname ) {
				queue = [];
				stop( job.element );
			} else if ( result && result.sitemaps ) {
				queue.push( { element: job.element, sitemap: true } );
			}
			pump();
		} );
	}

	function run( elements, sitemap, fresh ) {
		stopped = false;
		elements.forEach( function ( element ) {
			var queued = queue.some( function ( job ) {
				return job.element === element;
			} );
			if ( ! queued && ! element.hasAttribute( 'aria-busy' ) ) {
				queue.push( { element: element, sitemap: sitemap, fresh: fresh } );
			}
		} );
		pump();
	}

	document.addEventListener( 'click', function ( e ) {
		var link = e.target.closest( '[data-shrt-scan]' );
		if ( ! link ) {
			return;
		}
		e.preventDefault();
		run( 'all' === link.getAttribute( 'data-shrt-scan' ) ? all( '[data-shrt-status]' ) : [ link.closest( '[data-shrt-status]' ) ], false, true );
	} );

	run( all( '[data-shrt-status][data-outdated]' ), false, false );
	run( all( '[data-shrt-status][data-sitemaps]' ), true, false );

	// FAQ: open the question named in the hash, e.g. #faq-not-delivered.
	var question = window.location.hash ? document.getElementById( window.location.hash.slice( 1 ) ) : null;
	if ( question && 'DETAILS' === question.tagName ) {
		question.open = true;
		window.scrollTo( 0, question.getBoundingClientRect().top + window.pageYOffset - 48 );
	}

	// Forms with a save bar: unsaved changes, discard and a warning before leaving.
	all( 'form.shrt-dirty' ).forEach( function ( form ) {
		var state = form.querySelector( '.shrt-bar__state' ),
			discard = form.querySelector( '.shrt-bar__discard' ),
			saved = state.textContent,
			initial = null,
			dirty = false,
			submitting = false;

		function snapshot() {
			return new URLSearchParams( new FormData( form ) ).toString();
		}

		function update() {
			form.dispatchEvent( new CustomEvent( 'shrt:change' ) );
			if ( null === initial ) {
				return;
			}
			dirty = snapshot() !== initial;
			state.textContent = dirty ? c.labels.dirty : saved;
			state.classList.toggle( 'is-dirty', dirty );
			discard.hidden = ! dirty;
		}

		form.addEventListener( 'input', update );
		form.addEventListener( 'change', update );
		form.addEventListener( 'submit', function () {
			submitting = true;
		} );
		discard.addEventListener( 'click', function () {
			form.reset();
			update();
		} );
		window.addEventListener( 'beforeunload', function ( e ) {
			if ( dirty && ! submitting ) {
				e.preventDefault();
				e.returnValue = '';
			}
		} );

		form.shrtUpdate = update;
		form.shrtStart = function () {
			update();
			initial = snapshot();
			update();
		};
	} );

	// Settings: confirm a new default mode that switches more than one site, otherwise only "Blocking".
	var settings = document.querySelector( '.shrt-settings' );
	if ( settings ) {
		var savedMode = ( settings.querySelector( 'input[name="mode"]:checked' ) || {} ).value,
			confirmSites = settings.getAttribute( 'data-confirm-sites' );
		settings.addEventListener( 'submit', function ( e ) {
			var picked = settings.querySelector( 'input[name="mode"]:checked' ),
				question = '';
			if ( picked && picked.value !== savedMode ) {
				question = confirmSites ? confirmSites.replace( '%s', picked.getAttribute( 'data-label' ) ) : ( 'block' === picked.value ? c.labels.confirmBlock : '' );
			}
			if ( question && ! window.confirm( question ) ) {
				e.preventDefault();
				e.stopImmediatePropagation();
			}
		}, true );
	}

	// Editor.
	var form = document.querySelector( '.shrt-editor' );
	all( 'form.shrt-dirty' ).forEach( function ( other ) {
		if ( other !== form ) {
			other.shrtStart();
		}
	} );
	if ( ! form ) {
		return;
	}

	var data = JSON.parse( form.getAttribute( 'data-shrt' ) ),
		output = form.querySelector( '.shrt-output' ),
		note = form.querySelector( '.shrt-output__note' ),
		fields = form.elements,
		view = 'preview',
		added = data.added,
		live, // Undefined until the status check returns.
		previewKey = null,
		previewTimer,
		previewRequest = 0;

	function format( text, number ) {
		return text.replace( '%d', number ).replace( '%s', number );
	}

	function mode() {
		var checked = form.querySelector( 'input[name="site_mode"]:checked' );
		return checked && checked.value ? checked.value : data.defaultMode;
	}

	// The override file is delivered unless the site ignores it (switch, also before saving).
	function fileActive() {
		return null !== data.file && ! ( fields.ignore_file && fields.ignore_file.checked );
	}

	function rulesText() {
		var rules = fields.content || form.querySelector( '[data-shrt-panel="db"]' );
		return fileActive() ? data.file : ( rules ? rules.value.trim() : '' );
	}

	// The added block comes from the server (shawesome_robots_txt_added_block()), so it matches the robots.txt.
	function preview() {
		var body = new FormData( form ),
			request = ++previewRequest;
		body.set( 'action', 'shawesome_robots_txt_preview' );
		body.set( '_ajax_nonce', c.preview );
		body.set( 'rules_text', rulesText() );
		body.delete( 'content' );

		fetch( c.url, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				// Only the answer to the latest request counts.
				if ( request === previewRequest && json && json.success ) {
					added = json.data;
					render();
				}
			} )
			.catch( function () {} );
	}

	// Ask for a new block when the options or the rules change, not on every keystroke.
	function schedulePreview() {
		var body = new FormData( form ),
			key;
		body.delete( 'content' );
		key = new URLSearchParams( body ).toString() + '\n' + rulesText();
		if ( null === previewKey ) {
			previewKey = key; // State of the stored options, which data.added matches.
			return;
		}
		if ( key === previewKey ) {
			return;
		}
		previewKey = key;
		clearTimeout( previewTimer );
		previewTimer = setTimeout( preview, 300 );
	}

	function block( label, color, text ) {
		var wrap = document.createElement( 'div' ),
			title = document.createElement( 'div' ),
			pre = document.createElement( 'pre' );
		wrap.className = 'shrt-block';
		wrap.style.borderLeftColor = color;
		title.className = 'shrt-block__label';
		title.textContent = label;
		pre.textContent = text;
		wrap.appendChild( title );
		wrap.appendChild( pre );
		return wrap;
	}

	function render() {
		var notes = [];
		output.textContent = '';

		if ( 'live' === view ) {
			output.appendChild( block( c.labels.live, '#8c8f94', undefined === live ? c.scanning : ( null === live ? c.labels.liveError : live ) ) );
			notes.push( c.labels.liveNote );
		} else if ( 'block' === mode() || data.hidden ) {
			output.appendChild( block( c.labels.block, '#d63638', 'User-agent: *\nDisallow: /' ) );
			notes.push( data.physical ? c.labels.fileNote : ( data.hidden ? c.labels.hiddenNote : c.labels.blockNote ) );
		} else {
			var rules = rulesText();

			if ( 'base' === mode() && data.seo ) {
				output.appendChild( block( format( c.labels.seo, data.seo ), '#dcdcde', c.labels.seoText ) );
			}
			output.appendChild( block( fileActive() ? c.labels.file : c.labels.rules, '#2271b1', rules || c.labels.empty ) );
			if ( added && ! data.hidden ) {
				output.appendChild( block( c.labels.options, '#dba617', added ) );
			}
			if ( data.paths ) {
				output.appendChild( block( c.labels.paths, '#8c8f94', data.paths ) );
			}

			if ( data.physical ) {
				notes.push( c.labels.fileNote );
			} else if ( data.hidden ) {
				notes.push( c.labels.hiddenNote );
			} else {
				notes.push( 'exact' === mode() ? c.labels.exactNote : ( data.seo ? c.labels.baseNote : '' ) );
			}
		}

		note.textContent = notes.join( ' ' ).trim();
		note.hidden = ! note.textContent;
	}

	// Badges of the option groups: "rate", "block" (checked = blocked) and "sitemap" (checked = not added).
	function summaries() {
		// Site administrators get no options.
		if ( ! fields.crawl_delay ) {
			return;
		}
		fields.crawl_delay.disabled = ! fields.crawl_delay_on.checked;

		all( '[data-shrt-summary]', form ).forEach( function ( badge ) {
			var type = badge.getAttribute( 'data-shrt-summary' ),
				boxes = all( 'input[type="checkbox"]', badge.closest( 'details' ) ),
				on = boxes.filter( function ( box ) {
					return box.checked;
				} ).length,
				text,
				active;

			if ( 'rate' === type ) {
				active = fields.crawl_delay_on.checked;
				text = active ? format( c.labels.delay, parseInt( fields.crawl_delay.value, 10 ) || 10 ) : c.labels.noLimit;
			} else if ( 'block' === type ) {
				active = on > 0;
				text = active ? format( c.labels.blocked, on ) : c.labels.noneBlocked;
			} else {
				active = on > 0;
				text = active ? c.labels.notAdded : c.labels.added;
			}

			badge.textContent = text;
			badge.classList.toggle( 'is-active', active );
		} );
	}

	// In "Blocking" mode the other options are kept, but greyed out and not usable.
	function blocking() {
		var blocked = 'block' === mode() || data.hidden,
			blockable = form.querySelector( '.shrt-blockable' );
		blockable.inert = blocked;
		blockable.toggleAttribute( 'inert', blocked );
		form.querySelector( '.shrt-blocked-note' ).hidden = ! blocked;
	}

	form.addEventListener( 'shrt:change', function () {
		blocking();
		summaries();
		schedulePreview();
		render();
	} );

	form.addEventListener( 'shrt:live', function ( e ) {
		live = e.detail;
		if ( download ) {
			download.disabled = null === live;
		}
		render();
	} );

	// Download of the live robots.txt, from the text the status check loaded.
	var download = form.querySelector( '[data-shrt-download]' );
	if ( download ) {
		download.addEventListener( 'click', function () {
			var link = document.createElement( 'a' );
			link.href = URL.createObjectURL( new Blob( [ live ], { type: 'text/plain' } ) );
			link.download = 'robots.txt';
			link.click();
			URL.revokeObjectURL( link.href );
		} );
	}

	all( '[data-shrt-view]', form ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			view = button.getAttribute( 'data-shrt-view' );
			all( '[data-shrt-view]', form ).forEach( function ( other ) {
				other.setAttribute( 'aria-pressed', other === button ? 'true' : 'false' );
			} );
			render();
		} );
	} );

	// Option groups: remember which ones the viewer opened or closed (per browser, may be unavailable).
	var groupsKey = 'shawesomeRobotsTxtGroups',
		groups = {};
	try {
		groups = JSON.parse( window.localStorage.getItem( groupsKey ) ) || {};
	} catch ( err ) {}
	all( 'details.shrt-group', form ).forEach( function ( details ) {
		// The first field names the group, independent of the language and of groups shown only sometimes.
		var input = details.querySelector( 'input' ),
			key = input ? input.name + '=' + input.value : '';
		if ( ! key ) {
			return;
		}
		if ( 'boolean' === typeof groups[ key ] ) {
			details.open = groups[ key ];
		}
		details.addEventListener( 'toggle', function () {
			groups[ key ] = details.open;
			try {
				window.localStorage.setItem( groupsKey, JSON.stringify( groups ) );
			} catch ( err ) {}
		} );
	} );

	form.shrtStart();
}( window.shawesomeRobotsTxt ) );
