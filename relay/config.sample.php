<?php
/**
 * Smart SEO AI relay — settings.
 * Copy this file to config.php (same folder) and fill it in. config.php is PHP, so it is never shown to visitors.
 */
return array(

	// The Google service-account key (the JSON file downloaded from Google Cloud).
	// Either paste the whole JSON between the quotes, or give the path of the file,
	// preferably outside the public web folder, e.g. '/home/USER/gsc-key.json'.
	'service_account' => '',

	// One entry per WordPress site that may use this relay.
	// key   : a random secret of at least 32 characters (the relay's home page shows a fresh one each time it is opened before setup).
	//         The same key goes into the plugin: Smart SEO AI › سرچ کنسول › سرور واسط.
	// sites : the Search Console properties this site may read, exactly as Search Console names them,
	//         e.g. 'sc-domain:example.com' or 'https://www.example.com/'. Leave empty to allow every property of the service account.
	'clients'         => array(
		'my-site' => array(
			'key'   => 'PUT-A-RANDOM-KEY-OF-AT-LEAST-32-CHARACTERS-HERE',
			'sites' => array( 'sc-domain:example.com' ),
		),
	),

	// Minutes a Google answer is reused before asking Google again. When Google fails, the last answer is used anyway.
	'cache_minutes'   => 60,

	// Where the relay keeps its cache and token. Default: the "data" folder next to this file.
	// 'data_dir'     => '/home/USER/ssai-relay-data',
);
