/**
 * Hopwatch - starts the Application Insights JavaScript SDK without cookies or browser storage.
 *
 * @package Hopwatch
 */
( function () {
	'use strict';

	var config = window.hopwatchConfig;
	if ( ! config || ! window.Microsoft || ! window.Microsoft.ApplicationInsights ) {
		return;
	}

	try {
		var appInsights = new window.Microsoft.ApplicationInsights.ApplicationInsights( {
			config: {
				connectionString: config.connectionString,
				disableCookiesUsage: true,
				// Store nothing in the visitor's browser (no localStorage or sessionStorage either).
				isStorageUseDisabled: true,
				enableSessionStorageBuffer: false,
				disableFetchTracking: true,
				disableAjaxTracking: true,
				enableUnhandledPromiseRejectionTracking: true,
				// Never download remote SDK configuration; only the configured ingestion endpoint is contacted.
				extensionConfig: {
					AppInsightsCfgSyncPlugin: { syncMode: 0, cfgUrl: '', blkCdnCfg: true }
				},
				// No SDK self-diagnostics telemetry.
				featureOptIn: {
					SdkStats: { mode: 2 }
				}
			}
		} );
		appInsights.loadAppInsights();
		appInsights.addTelemetryInitializer( function ( item ) {
			item.tags = item.tags || {};
			item.tags[ 'ai.cloud.role' ] = config.roleName;
		} );
		appInsights.trackPageView( { properties: { serverOperationId: config.operationId } } );
	} catch ( e ) {
		// Monitoring must never break the site.
	}
}() );
