/**
 * shawesome robots.txt – script of the plugin page.
 *
 * - Example rules button in the editor.
 * - Status: check sites on request (the editor also when it opens), then their sitemaps (shared queue, c.parallel at a time).
 * - Overview: batch check with progress and live counts, file override rows, notice.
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

	// Overview: file override rows and the notice about SEO plugins.
	document.addEventListener( 'click', function ( e ) {
		var toggle = e.target.closest( '.shrt-site__actions [aria-controls]' ),
			dismiss = e.target.closest( '[data-shrt-dismiss]' );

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

	// Status. A job checks a site or the next sitemap of a site. Shared queue for all jobs, at
	// most c.parallel at the same time. The next sitemap of a site is queued first and only after
	// its previous job, so a site is finished before many others start and never has two requests
	// running (they write the same stored status).
	var queue = [],
		active = {}, // Running jobs by site ID.
		notice = null;

	function cell( id ) {
		return document.querySelector( '[data-shrt-status="' + id + '"]' );
	}

	// If the server gets no response from the host this page is open on, loopback requests are
	// blocked: the rest is skipped and reported once. Other sites that cannot be reached (e.g. a
	// domain that does not resolve) do not stop the check.
	function blocked() {
		var text = document.createElement( 'p' );
		if ( notice ) {
			notice.remove();
		}
		notice = document.createElement( 'div' );
		notice.className = 'notice notice-error inline';
		text.textContent = c.labels.loopback;
		notice.appendChild( text );
		document.querySelector( '.shrt-table-wrap' ).before( notice );
	}

	// Show the new status, in the overview with a new row. Keeps the focus and an open file override row.
	function show( id, html ) {
		var element = cell( id ),
			row = element.closest( '.shrt-site' ) || element,
			controls = 'a, button',
			focused = all( controls, row ).indexOf( document.activeElement ),
			open = row.querySelector( '[aria-expanded="true"]' ),
			template = document.createElement( 'template' );

		template.innerHTML = html; // Escaped on the server.
		if ( row === element ) {
			element.replaceChildren( template.content );
		} else {
			row.replaceWith( template.content );
			row = cell( id ).closest( '.shrt-site' );
			if ( open ) {
				row.querySelector( '[aria-expanded]' ).click();
			}
		}
		if ( -1 !== focused ) {
			( all( controls, row )[ focused ] || row.querySelector( controls ) ).focus();
		}
	}

	function check( job ) {
		var element = cell( job.id ),
			body = new FormData();
		body.append( 'action', job.sitemap ? 'shawesome_robots_txt_sitemap' : 'shawesome_robots_txt_scan' );
		body.append( '_ajax_nonce', c.nonce );
		body.append( 'site_id', job.id );
		body.append( 'format', element ? element.getAttribute( 'data-shrt-format' ) : '' );
		if ( job.fresh ) {
			body.append( 'fresh', '1' );
		}
		if ( element ) {
			if ( ! job.sitemap ) {
				job.focus = element.contains( document.activeElement );
				element.textContent = c.scanning;
			}
			element.setAttribute( 'aria-busy', 'true' );
		}

		// Sitemap checks run in the background: requests the user starts go first.
		return fetch( c.url, { method: 'POST', body: body, credentials: 'same-origin', priority: job.sitemap ? 'low' : 'auto' } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					throw new Error();
				}
				if ( element ) {
					show( job.id, json.data.html );
					element = cell( job.id );
					element.removeAttribute( 'aria-busy' );
					if ( job.focus && document.activeElement === document.body ) {
						if ( ! element.querySelector( '[data-shrt-scan]' ) ) {
							element.tabIndex = -1; // No link left (site with a path): the cell itself keeps the place.
						}
						( element.querySelector( '[data-shrt-scan]' ) || element ).focus();
					}
					if ( ! job.sitemap ) {
						element.dispatchEvent( new CustomEvent( 'shrt:live', { bubbles: true, detail: json.data.live } ) );
					}
				}
				return json.data;
			} )
			.catch( function () {
				if ( element ) {
					element.textContent = c.failed;
					element.removeAttribute( 'aria-busy' );
				}
			} );
	}

	function pump() {
		while ( Object.keys( active ).length < c.parallel && queue.length ) {
			start( queue.shift() );
		}
	}

	function start( job ) {
		active[ job.id ] = job;
		check( job ).then( function ( result ) {
			var site = sites[ job.id ];
			delete active[ job.id ];

			if ( result && site ) {
				site.level = result.level;
				site.todo = result.sitemaps ? 'sitemaps' : '';
				site.time = Date.now() / 1000;
				count();
			}
			if ( result && result.unreachable && queue.length && site && site.main ) {
				stop();
				blocked();
			}
			if ( result && result.sitemaps && ! ( job.batch && job.batch.stopped ) ) {
				queue.unshift( { id: job.id, sitemap: true, batch: job.batch } );
			} else if ( job.batch ) {
				progress( job.batch, result );
			}
			pump();
		} );
	}

	// Overview: all sites of the network by ID, not only the visible ones.
	var sites = {},
		bar = document.querySelector( '.shrt-batch' ),
		batch = null;

	function outdated() {
		return Object.keys( sites ).filter( function ( id ) {
			return sites[ id ].todo;
		} );
	}

	function count() {
		var counts = { todo: outdated().length };
		Object.keys( sites ).forEach( function ( id ) {
			counts[ sites[ id ].level ] = ( counts[ sites[ id ].level ] || 0 ) + 1;
		} );
		all( '[data-shrt-count]' ).forEach( function ( element ) {
			var key = element.getAttribute( 'data-shrt-count' );
			if ( key ) {
				element.textContent = counts[ key ] || 0;
			}
		} );
	}

	// Text next to the buttons; screen readers get it only at the given moments.
	function say( text, announce ) {
		bar.querySelector( '.shrt-batch__text' ).textContent = text;
		if ( announce ) {
			bar.querySelector( '[role="status"]' ).textContent = text;
		}
	}

	function running( on ) {
		var stopButton = bar.querySelector( '[data-shrt-stop]' ),
			focused = bar.contains( document.activeElement );
		stopButton.hidden = ! on;
		bar.querySelector( 'progress' ).hidden = ! on;
		all( '[data-shrt-batch]', bar ).forEach( function ( button ) {
			button.disabled = on || ( 'outdated' === button.getAttribute( 'data-shrt-batch' ) && ! outdated().length );
		} );
		if ( focused ) {
			( on ? stopButton : bar.querySelector( '[data-shrt-batch="all"]' ) ).focus();
		}
	}

	// One site of the batch is finished, or was the last one running after a stop.
	function progress( current, result ) {
		var steps = Math.floor( 4 * current.done / current.total ),
			text;
		if ( result ) {
			current.done += result.sitemaps ? 0 : 1;
		} else {
			current.done++;
			current.failed++;
		}
		text = c.labels.progress.replace( '%1$s', current.done ).replace( '%2$s', current.total );
		if ( current.failed ) {
			text += ' · ' + c.labels.failedChecks.replace( '%s', current.failed );
		}
		bar.querySelector( 'progress' ).value = current.done;

		if ( ! queue.concat( Object.values( active ) ).some( function ( job ) {
			return job.batch;
		} ) ) {
			batch = null;
			running( false );
			say( ( current.done < current.total ? c.labels.stopped : c.labels.complete ) + ' ' + text, true );
		} else {
			say( text, Math.floor( 4 * current.done / current.total ) > steps );
		}
	}

	// Requests already running finish, the rest is dropped.
	function stop() {
		if ( batch ) {
			batch.stopped = true;
		}
		queue = queue.filter( function ( job ) {
			return ! job.batch;
		} );
	}

	// Check all or the outdated sites: the site this page is open on first (see blocked()), then the oldest check.
	function runBatch( mode ) {
		var ids = 'all' === mode ? Object.keys( sites ) : outdated();
		ids = ids.filter( function ( id ) {
			return ! active[ id ];
		} );
		if ( batch || ! ids.length ) {
			return;
		}
		ids.sort( function ( a, b ) {
			return sites[ b ].main - sites[ a ].main || sites[ a ].time - sites[ b ].time || a - b;
		} );
		if ( notice ) {
			notice.remove();
		}

		batch = { total: ids.length, done: 0, failed: 0, stopped: false };
		bar.querySelector( 'progress' ).max = batch.total;
		bar.querySelector( 'progress' ).value = 0;
		queue = queue.filter( function ( job ) {
			return -1 === ids.indexOf( job.id );
		} ).concat( ids.map( function ( id ) {
			return { id: id, sitemap: 'all' !== mode && 'sitemaps' === sites[ id ].todo, fresh: 'all' === mode, batch: batch };
		} ) );
		running( true );
		say( c.labels.progress.replace( '%1$s', 0 ).replace( '%2$s', batch.total ), true );
		pump();
	}

	// "Check again": before the rest of a running batch.
	function runOne( id ) {
		var queued = queue.filter( function ( job ) {
			return job.id === id;
		} )[ 0 ];
		if ( active[ id ] ) {
			return;
		}
		queue = queue.filter( function ( job ) {
			return job !== queued;
		} );
		queue.unshift( { id: id, fresh: true, batch: queued ? queued.batch : null } );
		pump();
	}

	document.addEventListener( 'click', function ( e ) {
		var link = e.target.closest( '[data-shrt-scan]' ),
			button = e.target.closest( '[data-shrt-batch]' ),
			stopButton = e.target.closest( '[data-shrt-stop]' );

		if ( link ) {
			e.preventDefault();
			runOne( link.closest( '[data-shrt-status]' ).getAttribute( 'data-shrt-status' ) );
		} else if ( button ) {
			runBatch( button.getAttribute( 'data-shrt-batch' ) );
		} else if ( stopButton ) {
			stop();
		}
	} );

	if ( bar ) {
		JSON.parse( document.getElementById( 'shrt-sites' ).textContent ).forEach( function ( site ) {
			sites[ site.id ] = site;
		} );
		if ( bar.hasAttribute( 'data-shrt-start' ) ) {
			// A reload must not start it again.
			var address = new URL( window.location.href );
			address.searchParams.delete( 'check' );
			window.history.replaceState( null, '', address );
			runBatch( 'all' );
		}
	}

	// The editor checks its site when it opens.
	all( '[data-shrt-format="pills"]' ).forEach( function ( element ) {
		queue.push( { id: element.getAttribute( 'data-shrt-status' ) } );
	} );
	pump();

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
