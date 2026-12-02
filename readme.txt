=== Hopwatch ===
Contributors: s3bast1aan
Tags: monitoring, performance, errors, azure, telemetry
Requires at least: 6.3
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sends page requests and fatal PHP errors from your site to Azure Application Insights, with optional cookieless browser monitoring.

== Description ==

**Know when your site is slow or broken — before your visitors tell you.**

Hopwatch sends the requests and fatal errors of your WordPress site to your own Azure Application Insights resource. You see slow pages and crashes in the same place as the rest of your Azure monitoring, with the plugin or theme that caused each error already identified.

= What you get =

* **Every fatal error, with its source.** Uncaught exceptions and fatal PHP errors are reported with message, file and line, plus the plugin or theme they came from (for example "plugins/example-plugin"). Warnings and notices are not reported as failures, so a page that works never shows up as broken.
* **Page timings.** Each request is reported with path, duration, status code, request type (page, REST, cron, AJAX, admin) and peak memory use. Find your slowest pages under Performance.
* **Optional browser monitoring.** Page load times and JavaScript errors from real visitors, without cookies and without storing anything in their browser.
* **Sampling that keeps what matters.** Report a percentage of normal requests to control volume; fatal errors, failed (5xx) and slow (3 seconds or more) requests are always reported.

= Built to stay out of the way =

* On servers with PHP-FPM, such as Azure App Service on Linux, data is sent after the page has been delivered, so visitors never wait for it.
* If Application Insights cannot be reached, your site keeps working.
* Nothing is sent anywhere until you switch on "Send telemetry" in the settings, even if a connection string is already present on the server.
* Query strings are never sent, and the WordPress heartbeat is ignored.

= Set up in a minute =

On Azure App Service with Application Insights enabled, the plugin can use the existing `APPLICATIONINSIGHTS_CONNECTION_STRING` setting. Elsewhere, paste the connection string from your Application Insights resource. A "Send test message" button confirms the connection, and sending starts once you switch on "Send telemetry".

Hopwatch is an independent product by Syndicate.Consulting and is not affiliated with, sponsored by or endorsed by Microsoft. Microsoft, Azure and Application Insights are trademarks of the Microsoft group of companies.

== External services ==

This plugin sends data to **Azure Application Insights**, a monitoring service by Microsoft, so that you can view your site's performance and errors in your own Application Insights resource. Nothing is sent until an administrator switches on "Send telemetry" in Settings > Hopwatch (it is off by default) and a connection string is available (in the plugin settings, as the `APPLICATIONINSIGHTS_CONNECTION_STRING` environment variable or as a constant with that name). A connection string on the server alone never starts sending.

Where data is sent: the ingestion endpoint named in your connection string, which is a Microsoft Application Insights address such as `https://<region>.in.applicationinsights.azure.com`. If the connection string names no endpoint, Microsoft's default endpoint `https://dc.services.visualstudio.com` is used. Only `https` addresses on the public internet are accepted.

What is sent, and when:

* At the end of every reported request, from your server to the ingestion endpoint in your connection string: the request method, path and host (without query string), duration, status code, request type, WordPress and PHP version, peak memory use, the site name you configured, the server instance name and the visitor's IP address (used by Application Insights to determine the country; Application Insights masks IP addresses by default).
* When a fatal PHP error occurs, additionally: the error message, file name and line number.
* When you click "Send test message" (also while sending is switched off): a test message containing your site address.
* Only when browser monitoring is enabled: the visitor's browser sends page views, page load times and JavaScript errors directly to the same endpoint, including the page address and browser details. Nothing is stored in the visitor's browser: no cookies, no localStorage and no sessionStorage.

The JavaScript SDK used for browser monitoring is included in the plugin; no scripts are loaded from external servers. The original SDK can download a remote configuration file from Microsoft; Hopwatch has removed that address from the bundled copy and switches the feature off, together with the SDK's own usage statistics. The visitor's browser therefore contacts no server other than the ingestion endpoint in your connection string.

Azure Application Insights is provided by Microsoft Corporation:

* Terms of use: https://www.microsoft.com/licensing/terms/
* Privacy statement: https://privacy.microsoft.com/privacystatement

== Installation ==

1. Install and activate the plugin. Nothing is sent yet.
2. Go to Settings > Hopwatch.
3. If your server has the `APPLICATIONINSIGHTS_CONNECTION_STRING` setting (for example as an Azure App Service application setting), the plugin uses it. Otherwise, paste the connection string of your Application Insights resource (Azure portal > your Application Insights resource > Overview > Connection String).
4. Click "Send test message" to check the connection.
5. Switch on "Send telemetry" and save.

== Frequently Asked Questions ==

= Where do I find the data? =

In the Azure portal, in your Application Insights resource: Failures > Exceptions for errors, Performance for slow pages, and Logs for queries such as `exceptions | order by timestamp desc`.

= Does it report warnings and notices? =

No. Only fatal errors are reported, so a page that works is never reported as failed.

= How do I reduce the amount of data? =

Lower "Request sampling" in the settings. Fatal errors, failed (5xx) requests and requests taking 3 seconds or more are always reported.

= Are requests in wp-admin reported? =

Only failed ones, unless you enable "Admin area". The WordPress heartbeat is never reported.

= Does browser monitoring use cookies? =

No. It also stores nothing else in the visitor's browser (no localStorage or sessionStorage). It does send data from the visitor's browser to Application Insights, so mention it in your privacy policy.

== Screenshots ==

1. Settings page: connection status, sampling, browser monitoring and a one-click connection test.

== Changelog ==

= 1.0.0 =
* First public release.

== Upgrade Notice ==

= 1.0.0 =
First public release.

== Third-party libraries ==

* Application Insights JavaScript SDK 3.4.6 by Microsoft, MIT License (see `assets/js/applicationinsights-LICENSE.txt`). Source: https://github.com/microsoft/ApplicationInsights-JS (npm package @microsoft/applicationinsights-web, browser/es5 build). Modified: the default remote configuration URL has been removed.
