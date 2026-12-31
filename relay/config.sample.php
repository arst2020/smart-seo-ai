<?php
/**
 * Smart SEO AI relay — settings.
 * Copy this file to config.php (same folder) and fill it in. config.php is PHP, so it is never shown to visitors.
 *
 * Google access: choose ONE of the two ways below.
 *   A) Service account: a key file from Google Cloud; the service account's email must be added as a user in Search Console.
 *   B) Google sign-in (OAuth): you sign in once on the relay page with your own Google account (the Search Console owner).
 *      Use this when Search Console refuses to add the service account ("email not found").
 */
return array(

	// A) Service account — the JSON file from Google Cloud. Give the path of the file, preferably outside the public
	//    web folder (e.g. '/home/USER/gsc-key.json'), or paste the whole JSON between the quotes. Leave '' when using B.
	'service_account' => '',

	// B) Google sign-in — an OAuth client of type "Web application" from Google Cloud (Credentials › Create credentials ›
	//    OAuth client ID). Its "Authorized redirect URI" must be this relay's address, shown on the relay page.
	'oauth'           => array(
		'client_id'     => '',
		'client_secret' => '',
	),

	// Password of the relay page's "Sign in with Google" button (B only). At least 12 characters.
	'admin_password'  => '',

	// One entry per WordPress site that may use this relay.
	// key   : a random secret of at least 32 characters (the relay page shows a fresh one before setup).
	//         The same key goes into the plugin: Smart SEO AI › سرچ کنسول › سرور واسط.
	// sites : the Search Console properties this site may read, exactly as Search Console names them,
	//         e.g. 'sc-domain:example.com' or 'https://www.example.com/'. Leave empty to allow every property.
	// ga    : (optional) Google Analytics 4 properties this site may read, e.g. 'properties/123456789'.
	//         Leave out or empty to allow every property the Google account can see.
	'clients'         => array(
		'my-site' => array(
			'key'   => 'PUT-A-RANDOM-KEY-OF-AT-LEAST-32-CHARACTERS-HERE',
			'sites' => array( 'sc-domain:example.com' ),
			'ga'    => array(),
		),
	),

	// Minutes a Google answer is reused before asking Google again. When Google fails, the last answer is used anyway.
	'cache_minutes'   => 60,

	// Optional:
	// 'auth'       => 'oauth',                     // Force 'service' or 'oauth' when both A and B are filled in.
	// 'public_url' => 'https://gsc.example.com/',  // The relay's address, if it is detected wrongly behind a proxy.
	// 'data_dir'   => '/home/USER/ssai-relay-data', // Where cache and sign-in are kept (default: "data" next to this file).
);
