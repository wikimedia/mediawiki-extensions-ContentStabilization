/* eslint-disable camelcase */
( function ( mw ) {

	mw.hook( 'enhanced.versionhistory' ).add( ( gridCfg ) => {
		gridCfg.style = '';

		gridCfg.columns.sp_state = {
			headerText: mw.message( 'contentstabilization-versionhistory-grid-header-state' ).text(),
			type: 'text',
			sortable: false
		};

		gridCfg.columns.sp_approver = {
			headerText: mw.message( 'contentstabilization-versionhistory-grid-header-approver' ).text(),
			type: 'user',
			showImage: true,
			sortable: false
		};

		gridCfg.columns.sp_approve_ts = {
			headerText: mw.message( 'contentstabilization-versionhistory-grid-header-approval-date' ).text(),
			type: 'text',
			sortable: false,
			hidden: true
		};

		gridCfg.columns.sp_approve_comment = {
			headerText: mw.message( 'contentstabilization-versionhistory-grid-header-approval-comment' ).text(),
			type: 'text',
			sortable: false,
			hidden: true
		};
		gridCfg.columns.removeApproval = {
			type: 'action',
			title: mw.message( 'contentstabilization-versionhistory-grid-header-remove-approval-title' ).text(),
			actionId: 'removeApproval',
			icon: 'unFlag',
			shouldShow: function ( row ) {
				return row.sp_approved;
			}
		};
	} );

	// eslint-disable-next-line prefer-arrow-callback
	mw.hook( 'enhanced.versionhistory.rowAction' ).add( function ( action, row ) {
		if ( action === 'removeApproval' && row.sp_approved ) {
			const revId = parseInt( row.id );
			OO.ui.confirm( mw.message( 'contentstabilization-versionhistory-remove-approval-confirm' ).text() ).done(
				// eslint-disable-next-line prefer-arrow-callback
				function ( confirmed ) {
					if ( !confirmed ) {
						return;
					}
					$.ajax( {
						url: mw.util.wikiScript( 'rest' ) + '/content_stabilization/' + revId,
						type: 'DELETE',
						success: function () {
							location.reload();
						}
					} );
				} );
		}
	} );

}( mediaWiki ) );
