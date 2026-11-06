/* eslint-disable camelcase */
$( () => {
	const $cnt = $( '#contentstabilization' );
	if ( $cnt.length === 0 ) {
		return;
	}
	const panel = new OOJSPlus.ui.data.GridWidget( {
		deletable: false,
		style: 'differentiate-rows',
		exportable: true,
		stateId: 'contentstabilization-overview',
		columns: {
			page_display_text: {
				headerText: mw.message( 'contentstabilization-overview-header-title' ).text(),
				type: 'url',
				sortable: true,
				filter: {
					type: 'text'
				},
				urlProperty: 'page_link',
				autoClosePopup: true
			},
			status: {
				headerText: mw.message( 'contentstabilization-overview-header-status' ).text(),
				type: 'text',
				sortable: true,
				filter: {
					type: 'list',
					list: [
						{ data: 'unstable', label: mw.message( 'contentstabilization-status-unstable' ).text() },
						{ data: 'stable', label: mw.message( 'contentstabilization-status-stable' ).text() },
						{ data: 'first-unstable', label: mw.message( 'contentstabilization-status-first-unstable' ).text() }
					]
				},
				autoClosePopup: true
			},
			has_changed_inclusions: {
				headerText: mw.message( 'contentstabilization-overview-header-is-in-sync' ).text(),
				type: 'boolean',
				valueParser: function ( value ) {
					return value === false;
				}
			},
			last_approver: {
				headerText: mw.message( 'contentstabilization-overview-header-has-changed-last-approver' ).text(),
				type: 'user',
				sortable: false,
				filter: false
			},
			last_stable_ts: {
				headerText: mw.message( 'contentstabilization-overview-header-has-changed-last-stable-ts' ).text(),
				type: 'text',
				sortable: true,
				width: 180
			},
			last_comment: {
				headerText: mw.message( 'contentstabilization-overview-header-has-changed-last-comment' ).text(),
				type: 'text'
			}
		},
		store: new OOJSPlus.ui.data.store.RemoteRestStore( {
			path: 'content_stabilization/list',
			sorter: {
				page_title: {
					direction: 'ASC'
				}
			}
		} ),
		// Export all rows matching the current filters and sorting, with the visible columns
		provideExportData: () => panel.getExportData(),
		showExportCount: true
	} );

	$cnt.append( panel.$element );
} );
