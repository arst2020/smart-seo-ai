<?php
/**
 * Self-update from GitHub releases, signed.
 *
 * Pushing to the "release" branch runs .github/workflows/release.yml, which builds the zip, signs it
 * (Ed25519, secret SSAI_SIGNING_KEY) and publishes it as a GitHub release "vX.Y.Z" with the files
 * smart-seo-ai.zip and smart-seo-ai.zip.sig. The plugin offers the newest release and, before
 * installing, checks that the zip's SHA-256 and version are signed by one of the public keys below.
 * A zip that is unsigned, modified, or signed for another version is refused, so a stolen GitHub
 * account alone cannot push code to the sites.
 *
 * Token: define( 'SSAI_GITHUB_TOKEN', 'github_pat_…' ) in wp-config.php, or enter it on the plugin's
 * "به‌روزرسانی" page. A fine-grained token with "Contents: Read-only" on this one repository is enough.
 */
defined( 'ABSPATH' ) || exit;

class SSAI_Updater {

	/** Public keys (base64 Ed25519) whose signatures are accepted. Add a new key here to rotate. */
	const KEYS = array( '2iuyV2mZLrECjSBfOKdJUhHYq5HLc4aCxCcbhW/5mi4=' );
	const ASSET = 'smart-seo-ai.zip';

	private $file;
	private $basename;
	private $slug;
	private $repo;
	private $version;
	private $parent;
	private $page;
	private $opt;
	private $cache;
	private $branch;
	private $bad_token = false;

	/**
	 * @param string $file    Main plugin file.
	 * @param string $repo    "owner/repo".
	 * @param string $version Installed version.
	 * @param string $parent  Admin menu slug to attach the "Updates" page to.
	 */
	public function __construct( $file, $repo, $version, $parent, $branch = 'release' ) {
		$this->branch   = $branch;
		$this->file     = $file;
		$this->basename = plugin_basename( $file );
		$this->slug     = dirname( $this->basename );
		$this->repo     = $repo;
		$this->version  = $version;
		$this->parent   = $parent;
		$this->page     = $this->slug . '-updates';
		$this->opt      = str_replace( '-', '_', $this->slug ) . '_github_token';
		$this->cache    = str_replace( '-', '_', $this->slug ) . '_gh_release';

		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'inject_update' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_info' ), 20, 3 );
		add_filter( 'http_request_args', array( $this, 'auth_download' ), 10, 2 );
		add_filter( 'upgrader_source_selection', array( $this, 'fix_folder' ), 10, 4 );
		add_filter( 'upgrader_pre_download', array( $this, 'verified_download' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( $this, 'purge' ), 10, 2 );
		add_filter( 'plugin_action_links_' . $this->basename, array( $this, 'action_link' ) );
		add_action( 'admin_menu', array( $this, 'menu' ), 99 );
		add_action( 'admin_post_' . $this->page, array( $this, 'handle_form' ) );
		add_action( 'load-update-core.php', array( $this, 'maybe_force' ) );
		add_action( 'load-update-core.php', array( $this, 'sync' ), 20 );
		add_action( 'load-plugins.php', array( $this, 'sync' ) );
		add_action( 'load-update.php', array( $this, 'before_upgrade' ) );
	}

	/**
	 * WordPress only re-reads the update list every 12 hours, so its saved list can still say
	 * "no update" after a new version was published. Put our latest version into it now.
	 */
	public function sync( $force = false ) {
		$r = $this->latest( true === $force );
		if ( is_wp_error( $r ) ) {
			return;
		}
		$t = get_site_transient( 'update_plugins' );
		if ( ! is_object( $t ) ) {
			$t = new stdClass();
		}
		$t->checked                    = isset( $t->checked ) && is_array( $t->checked ) ? $t->checked : array();
		$t->checked[ $this->basename ] = $this->version;
		$t->response                   = isset( $t->response ) && is_array( $t->response ) ? $t->response : array();
		$t->no_update                  = isset( $t->no_update ) && is_array( $t->no_update ) ? $t->no_update : array();
		$had                           = isset( $t->response[ $this->basename ]->new_version ) ? $t->response[ $this->basename ]->new_version : '';
		$want                          = version_compare( $r['version'], $this->version, '>' ) ? $r['version'] : '';
		if ( $had !== $want ) {
			if ( ! isset( $t->last_checked ) ) {
				$t->last_checked = time();
			}
			set_site_transient( 'update_plugins', $t ); // Our pre_set filter fills in the entry.
		}
	}

	/** Clicking "update" re-checks GitHub first, so the newest version is installed. */
	public function before_upgrade() {
		$action = isset( $_GET['action'] ) ? sanitize_key( $_GET['action'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$plugin = isset( $_GET['plugin'] ) ? wp_unslash( $_GET['plugin'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
		$bulk   = isset( $_POST['checked'] ) ? (array) wp_unslash( $_POST['checked'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
		if ( ( 'upgrade-plugin' === $action && $plugin === $this->basename ) || ( in_array( $action, array( 'update-selected', 'do-plugin-upgrade' ), true ) && in_array( $this->basename, $bulk, true ) ) ) {
			$this->sync( true );
		}
	}

	/* ---------------- GitHub ---------------- */

	public function token() {
		if ( defined( 'SSAI_GITHUB_TOKEN' ) && SSAI_GITHUB_TOKEN ) {
			return (string) SSAI_GITHUB_TOKEN;
		}
		return (string) get_option( $this->opt, '' );
	}

	private function api( $path, $raw = false ) {
		$headers = array(
			'Accept'               => $raw ? 'application/vnd.github.raw' : 'application/vnd.github+json',
			'X-GitHub-Api-Version' => '2022-11-28',
			'User-Agent'           => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . $this->slug,
		);
		if ( $this->token() ) {
			$headers['Authorization'] = 'Bearer ' . $this->token();
		}
		$url = ( '/../../user' === $path ) ? 'https://api.github.com/user' : 'https://api.github.com/repos/' . $this->repo . $path;
		$res = wp_remote_get( $url, array( 'timeout' => 15, 'headers' => $headers ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 401 === $code && isset( $headers['Authorization'] ) ) {
			// Public repository + expired token: work without it (and do not send it with the download).
			unset( $headers['Authorization'] );
			$this->bad_token = true;
			$res = wp_remote_get( $url, array( 'timeout' => 15, 'headers' => $headers ) );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
		}
		$body = (string) wp_remote_retrieve_body( $res );
		$data = json_decode( $body, true );
		if ( 200 !== $code ) {
			$msg = isset( $data['message'] ) ? $data['message'] : 'HTTP ' . $code;
			if ( 404 === $code ) {
				$msg = $this->token() ? 'مخزن پیدا نشد یا توکن به آن دسترسی ندارد.' : 'مخزن پیدا نشد؛ اگر مخزن خصوصی شده، توکن گیت‌هاب لازم است.';
			} elseif ( 401 === $code ) {
				$msg = 'توکن گیت‌هاب نامعتبر یا منقضی است.';
			} elseif ( 403 === $code ) {
				$msg = 'محدودیت درخواست گیت‌هاب؛ کمی بعد دوباره امتحان کنید (با توکن این محدودیت بسیار بیشتر است).';
			}
			return new WP_Error( 'gh_http', $msg );
		}
		return $raw ? $body : $data;
	}

	/**
	 * Version available on the release branch. Cached for 6 hours (errors for 30 minutes).
	 *
	 * @return array|WP_Error { version, zip, notes }
	 */
	public function latest( $force = false ) {
		$c = get_site_transient( $this->cache );
		if ( ! $force && is_array( $c ) ) {
			return isset( $c['error'] ) ? new WP_Error( 'gh_cached', $c['error'] ) : $c;
		}
		$rel = $this->api( '/releases/latest' );
		if ( is_wp_error( $rel ) ) {
			$err = false !== strpos( $rel->get_error_message(), 'پیدا نشد' ) ? 'هنوز هیچ نسخه امضاشده‌ای (GitHub Release) منتشر نشده است.' : $this->diagnose( $rel );
			set_site_transient( $this->cache, array( 'error' => $err ), 30 * MINUTE_IN_SECONDS );
			return new WP_Error( 'gh_none', $err );
		}
		$zip = '';
		$sig = '';
		foreach ( isset( $rel['assets'] ) ? (array) $rel['assets'] : array() as $a ) {
			if ( self::ASSET === $a['name'] ) {
				$zip = $a['browser_download_url'];
			} elseif ( self::ASSET . '.sig' === $a['name'] ) {
				$sig = $a['browser_download_url'];
			}
		}
		if ( ! preg_match( '/^v?(\d+(?:\.\d+)+)$/', isset( $rel['tag_name'] ) ? (string) $rel['tag_name'] : '', $m ) || ! $zip || ! $sig ) {
			$err = 'آخرین نسخه گیت‌هاب فایل zip یا امضای آن را ندارد؛ به‌روزرسانی امضانشده نصب نمی‌شود.';
			set_site_transient( $this->cache, array( 'error' => $err ), 30 * MINUTE_IN_SECONDS );
			return new WP_Error( 'gh_unsigned', $err );
		}
		$ref  = rawurlencode( $rel['tag_name'] );
		$best = array(
			'version' => $m[1],
			'zip'     => $zip,
			'sig'     => $sig,
			'notes'   => array(),
		);
		if ( version_compare( $best['version'], $this->version, '>' ) && class_exists( 'SSAI_Changelog' ) ) {
			// Persian change list from readme.txt of the new version.
			$readme = $this->api( '/contents/readme.txt?ref=' . $ref, true );
			if ( ! is_wp_error( $readme ) ) {
				foreach ( SSAI_Changelog::parse( (string) $readme ) as $v => $c ) {
					if ( version_compare( $v, $this->version, '>' ) ) {
						foreach ( $c['items'] as $it ) {
							$best['notes'][] = $v . ' — ' . $it;
						}
					}
				}
			}
		}
		if ( ! $best['notes'] && version_compare( $best['version'], $this->version, '>' ) ) {
			// Change list = commits whose subject starts with a newer version ("2.6.0: …").
			$commits = $this->api( '/commits?sha=' . $ref . '&per_page=40' );
			if ( ! is_wp_error( $commits ) ) {
				foreach ( (array) $commits as $cm ) {
					$line = strtok( (string) ( isset( $cm['commit']['message'] ) ? $cm['commit']['message'] : '' ), "\n" );
					if ( preg_match( '/^v?(\d+(?:\.\d+)+)\s*[:\-–]\s*(.+)$/u', $line, $mm ) && version_compare( $mm[1], $this->version, '>' ) ) {
						$best['notes'][] = $mm[1] . ' — ' . $mm[2];
					}
				}
			}
		}
		set_site_transient( $this->cache, $best, 6 * HOUR_IN_SECONDS );
		if ( $this->bad_token ) {
			set_site_transient( $this->cache . '_badtok', 1, 6 * HOUR_IN_SECONDS );
		}
		return $best;
	}

	/** Turn a failed request into a precise, actionable message. */
	private function diagnose( $error ) {
		if ( ! $this->token() ) {
			return 'ارتباط با گیت‌هاب برقرار نشد (اینترنت سرور یا محدودیت درخواست را بررسی کنید).';
		}
		$tok = $this->token();
		if ( preg_match( '/\s/', $tok ) || strlen( $tok ) < 30 ) {
			return 'توکن ذخیره‌شده ناقص است یا فاصله دارد؛ آن را دوباره کامل کپی و ذخیره کنید.';
		}
		$user = $this->api( '/../../user' );
		if ( is_wp_error( $user ) && false !== strpos( $user->get_error_message(), 'نامعتبر' ) ) {
			return 'توکن نامعتبر یا منقضی است. یک توکن جدید بسازید.';
		}
		$repo = $this->api( '' );
		if ( is_wp_error( $repo ) ) {
			$who = ( ! is_wp_error( $user ) && ! empty( $user['login'] ) ) ? ' (توکن متعلق به ' . $user['login'] . ' است)' : '';
			return 'توکن معتبر است ولی به مخزن ' . $this->repo . ' دسترسی ندارد' . $who . '. در تنظیمات توکن، بخش Repository access باید «Only select repositories» باشد و این مخزن انتخاب شده باشد؛ اگر Resource owner حساب دیگری است، توکن را با مالک arst2020 بسازید.';
		}
		$branch = $this->api( '/branches/' . rawurlencode( $this->branch ) );
		if ( is_wp_error( $branch ) ) {
			return 'توکن مخزن را می‌بیند ولی اجازه «Contents: Read-only» ندارد (یا شاخه ' . $this->branch . ' وجود ندارد). در تنظیمات توکن، بخش Permissions ← Repository permissions، گزینه Contents را روی Read-only بگذارید و ذخیره کنید.';
		}
		return 'توکن مخزن و شاخه را می‌بیند ولی خواندن فایل ممکن نشد؛ اجازه «Contents: Read-only» را بررسی کنید. (' . $error->get_error_message() . ')';
	}

	/* ---------------- Signature check ---------------- */

	/**
	 * Check a downloaded zip against its signature file.
	 *
	 * @return true|WP_Error
	 */
	public static function verify( $file, $sig_json, $min_version, $keys = null ) {
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return new WP_Error( 'ssai_sig', 'افزونه sodium در PHP این سرور نیست؛ امضای به‌روزرسانی قابل بررسی نیست.' );
		}
		$s = json_decode( (string) $sig_json, true );
		if ( ! is_array( $s ) || empty( $s['version'] ) || empty( $s['sha256'] ) || empty( $s['sig'] ) ) {
			return new WP_Error( 'ssai_sig', 'فایل امضای به‌روزرسانی نامعتبر است.' );
		}
		$sha = hash_file( 'sha256', $file );
		if ( ! hash_equals( (string) $s['sha256'], (string) $sha ) ) {
			return new WP_Error( 'ssai_sig', 'فایل دانلودشده با امضا یکی نیست (دستکاری شده یا ناقص است)؛ نصب نشد.' );
		}
		if ( ! version_compare( (string) $s['version'], (string) $min_version, '>' ) ) {
			return new WP_Error( 'ssai_sig', 'نسخه امضاشده از نسخه نصب‌شده جدیدتر نیست؛ نصب نشد.' );
		}
		$sig = base64_decode( (string) $s['sig'], true );
		$msg = "smart-seo-ai\n" . $s['version'] . "\n" . $sha;
		foreach ( null === $keys ? self::KEYS : (array) $keys as $k ) {
			$pk = base64_decode( $k, true );
			if ( $sig && $pk && SODIUM_CRYPTO_SIGN_BYTES === strlen( $sig ) && SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES === strlen( $pk ) && sodium_crypto_sign_verify_detached( $sig, $msg, $pk ) ) {
				return true;
			}
		}
		return new WP_Error( 'ssai_sig', 'امضای به‌روزرسانی معتبر نیست؛ نصب نشد.' );
	}

	/** Download our package ourselves and install it only if the signature checks out. */
	public function verified_download( $reply, $package, $upgrader, $hook_extra = array() ) {
		$prefix = 'https://github.com/' . $this->repo . '/releases/download/';
		$ours   = ( isset( $hook_extra['plugin'] ) && $hook_extra['plugin'] === $this->basename ) || 0 === strpos( (string) $package, $prefix );
		if ( false !== $reply || ! $ours ) {
			return $reply;
		}
		if ( 0 !== strpos( (string) $package, $prefix ) || ! preg_match( '#/' . preg_quote( self::ASSET, '#' ) . '$#', (string) $package ) ) {
			return new WP_Error( 'ssai_sig', 'بسته به‌روزرسانی از نسخه امضاشده گیت‌هاب نیست؛ نصب نشد.' );
		}
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$sig = wp_remote_get( $package . '.sig', array( 'timeout' => 20 ) );
		if ( is_wp_error( $sig ) || 200 !== (int) wp_remote_retrieve_response_code( $sig ) ) {
			return new WP_Error( 'ssai_sig', 'فایل امضای به‌روزرسانی دریافت نشد.' );
		}
		$file = download_url( $package, 300 );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$ok = self::verify( $file, wp_remote_retrieve_body( $sig ), $this->version );
		if ( is_wp_error( $ok ) ) {
			wp_delete_file( $file );
			return $ok;
		}
		return $file;
	}

	/* ---------------- WordPress update hooks ---------------- */

	public function inject_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}
		$r = $this->latest();
		if ( is_wp_error( $r ) ) {
			return $transient;
		}
		$item = (object) array(
			'id'            => 'github.com/' . $this->repo,
			'slug'          => $this->slug,
			'plugin'        => $this->basename,
			'new_version'   => $r['version'],
			'url'           => 'https://github.com/' . $this->repo,
			'package'       => $r['zip'],
			'tested'        => get_bloginfo( 'version' ),
			'icons'         => array(),
			'banners'       => array(),
			'compatibility' => new stdClass(),
		);
		if ( version_compare( $r['version'], $this->version, '>' ) ) {
			$transient->response[ $this->basename ] = $item;
		} else {
			unset( $transient->response[ $this->basename ] );
			$transient->no_update[ $this->basename ] = $item;
		}
		return $transient;
	}

	public function plugin_info( $res, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || $args->slug !== $this->slug ) {
			return $res;
		}
		$r = $this->latest();
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$d     = get_plugin_data( $this->file, false, false );
		$notes = ( ! is_wp_error( $r ) && $r['notes'] ) ? '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', $r['notes'] ) ) . '</li></ul>' : '<p>—</p>';
		return (object) array(
			'name'          => $d['Name'],
			'slug'          => $this->slug,
			'version'       => is_wp_error( $r ) ? $this->version : $r['version'],
			'author'        => $d['Author'],
			'homepage'      => 'https://github.com/' . $this->repo,
			'requires'      => $d['RequiresWP'],
			'requires_php'  => $d['RequiresPHP'],
			'tested'        => get_bloginfo( 'version' ),
			'download_link' => is_wp_error( $r ) ? '' : $r['zip'],
			'sections'      => array(
				'description' => wpautop( esc_html( $d['Description'] ) ),
				'changelog'   => $notes,
			),
		);
	}

	/** Send the token with the zip download (GitHub API → codeload redirect). */
	public function auth_download( $args, $url ) {
		if ( $this->token() && ! $this->bad_token && ! get_site_transient( $this->cache . '_badtok' ) && 0 === strpos( $url, 'https://api.github.com/repos/' . $this->repo . '/zipball/' ) ) {
			$args['headers']                  = isset( $args['headers'] ) ? (array) $args['headers'] : array();
			$args['headers']['Authorization'] = 'Bearer ' . $this->token();
			$args['headers']['Accept']        = 'application/vnd.github+json';
		}
		return $args;
	}

	/** GitHub zips extract to "owner-repo-sha/"; rename to the plugin folder. */
	public function fix_folder( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		global $wp_filesystem;
		$ours = ( isset( $hook_extra['plugin'] ) && $hook_extra['plugin'] === $this->basename )
			|| false !== stripos( basename( $source ), str_replace( '/', '-', $this->repo ) );
		if ( ! $ours || ! $wp_filesystem ) {
			return $source;
		}
		$target = trailingslashit( $remote_source ) . $this->slug . '/';
		if ( untrailingslashit( $source ) === untrailingslashit( $target ) ) {
			return $source;
		}
		if ( $wp_filesystem->exists( $target ) ) {
			$wp_filesystem->delete( $target, true );
		}
		return $wp_filesystem->move( untrailingslashit( $source ), untrailingslashit( $target ) )
			? $target
			: new WP_Error( 'gh_rename', 'تغییر نام پوشه افزونه پس از دانلود ممکن نشد.' );
	}

	public function purge( $upgrader = null, $options = array() ) {
		delete_site_transient( $this->cache );
	}

	/** "Check again" on Dashboard → Updates also refreshes our cache. */
	public function maybe_force() {
		if ( isset( $_GET['force-check'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$this->purge();
		}
	}

	/* ---------------- Admin page ---------------- */

	public function action_link( $links ) {
		$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=' . $this->page ) ) . '">به‌روزرسانی</a>';
		return $links;
	}

	public function menu() {
		add_submenu_page( $this->parent, 'به‌روزرسانی افزونه', 'به‌روزرسانی', 'update_plugins', $this->page, array( $this, 'render' ) );
	}

	public function handle_form() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( 'forbidden' );
		}
		check_admin_referer( $this->page );
		$msg = 'checked';
		if ( isset( $_POST['save_token'] ) && ! defined( 'SSAI_GITHUB_TOKEN' ) ) {
			$tok = isset( $_POST['token'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['token'] ) ), " \t\n\r\0\x0B'\"" ) : '';
			if ( ! empty( $_POST['clear_token'] ) ) {
				delete_option( $this->opt );
			} elseif ( '' !== $tok ) {
				update_option( $this->opt, $tok, false );
			}
			$msg = 'saved';
		}
		$this->purge();
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		wp_safe_redirect( admin_url( 'admin.php?page=' . $this->page . '&msg=' . $msg ) );
		exit;
	}

	public function render() {
		$r       = $this->latest();
		$has_new = ! is_wp_error( $r ) && version_compare( $r['version'], $this->version, '>' );
		if ( $has_new ) {
			$this->sync();
		}
		$const   = defined( 'SSAI_GITHUB_TOKEN' );
		$msg     = isset( $_GET['msg'] ) ? sanitize_key( $_GET['msg'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$auto    = in_array( $this->basename, (array) get_site_option( 'auto_update_plugins', array() ), true );
		?>
		<div class="wrap ssai" dir="rtl">
			<h1>به‌روزرسانی افزونه</h1>
			<?php if ( 'saved' === $msg ) : ?><div class="notice notice-success is-dismissible"><p>ذخیره شد و دوباره بررسی شد.</p></div><?php endif; ?>
			<?php if ( 'checked' === $msg ) : ?><div class="notice notice-info is-dismissible"><p>دوباره بررسی شد.</p></div><?php endif; ?>
			<table class="form-table" role="presentation">
				<tr><th>نسخه نصب‌شده</th><td><code><?php echo esc_html( $this->version ); ?></code></td></tr>
				<tr><th>آخرین نسخه در گیت‌هاب</th><td>
					<?php if ( is_wp_error( $r ) ) : ?>
						<span style="color:#b32d2e">بررسی ممکن نشد: <?php echo esc_html( $r->get_error_message() ); ?></span>
					<?php else : ?>
						<code><?php echo esc_html( $r['version'] ); ?></code>
						<?php echo $has_new ? ' <strong style="color:#00701a">— نسخه جدید موجود است</strong>' : ' — افزونه به‌روز است ✔'; ?>
					<?php endif; ?>
				</td></tr>
				<tr><th>مخزن</th><td><a href="<?php echo esc_url( 'https://github.com/' . $this->repo ); ?>" target="_blank" dir="ltr"><?php echo esc_html( $this->repo ); ?></a></td></tr>
				<tr><th>به‌روزرسانی خودکار</th><td><?php echo $auto ? 'فعال است' : 'غیرفعال'; ?> <span class="description">(از صفحه افزونه‌ها، ستون «به‌روزرسانی‌های خودکار» قابل تغییر است)</span></td></tr>
			</table>

			<?php if ( $has_new ) : ?>
				<?php if ( $r['notes'] ) : ?>
					<h2>تغییرات نسخه <?php echo esc_html( $r['version'] ); ?></h2>
					<ul style="list-style:disc;padding-right:20px"><?php foreach ( $r['notes'] as $n ) { echo '<li>' . esc_html( $n ) . '</li>'; } ?></ul>
				<?php endif; ?>
				<p><a class="button button-primary button-hero" href="<?php echo esc_url( wp_nonce_url( self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $this->basename ) ), 'upgrade-plugin_' . $this->basename ) ); ?>">به‌روزرسانی به نسخه <?php echo esc_html( $r['version'] ); ?></a></p>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( $this->page ); ?>">
				<?php wp_nonce_field( $this->page ); ?>
				<h2>توکن گیت‌هاب (اختیاری)</h2>
				<p class="description">مخزن عمومی است و به‌روزرسانی بدون توکن کار می‌کند. توکن فقط برای بالا بردن محدودیت درخواست گیت‌هاب (یا اگر مخزن خصوصی شود) لازم است. در گیت‌هاب: Settings ← Developer settings ← Fine-grained tokens ← Generate new token؛ در Repository access فقط <code dir="ltr"><?php echo esc_html( $this->repo ); ?></code> را انتخاب کنید و در Permissions فقط <code dir="ltr">Contents: Read-only</code> را بدهید.</p>
				<?php if ( $const ) : ?>
					<p>✔ توکن در <code>wp-config.php</code> تعریف شده است (<code dir="ltr">SSAI_GITHUB_TOKEN</code>).</p>
				<?php else : ?>
					<p>
						<input type="password" name="token" class="regular-text" dir="ltr" autocomplete="off" placeholder="<?php echo $this->token() ? '•••••••• (ذخیره شده)' : 'github_pat_…'; ?>">
						<?php if ( $this->token() ) : ?><label><input type="checkbox" name="clear_token" value="1"> حذف توکن</label><?php endif; ?>
					</p>
					<p class="description">امن‌تر: به‌جای این‌جا در wp-config.php بنویسید <code dir="ltr">define( 'SSAI_GITHUB_TOKEN', 'github_pat_…' );</code></p>
					<p><button class="button button-primary" name="save_token" value="1">ذخیره و بررسی</button> <button class="button" name="check" value="1">فقط بررسی دوباره</button></p>
				<?php endif; ?>
				<?php if ( $const ) : ?><p><button class="button" name="check" value="1">بررسی دوباره</button></p><?php endif; ?>
			</form>
		</div>
		<?php
	}
}
