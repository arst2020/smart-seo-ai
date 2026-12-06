<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AI usage control: requests, errors and tokens per service and day; an optional daily request limit;
 * an optional cache for identical requests; and the admin's own extra instructions (for every AI
 * request and per task), added to the plugin's prompts.
 */
class SSAI_AI_Usage {

	const LOG  = 'ssai_ai_usage';
	const OPT  = 'ssai_prompts';
	const DAYS = 60;

	/** Extra-instruction slots shown in the settings. */
	public static function tasks() {
		return array(
			'global'    => 'همه درخواست‌ها',
			'seo_title' => 'پیشنهاد عنوان سئو',
			'meta'      => 'پیشنهاد توضیحات متا',
			'keywords'  => 'پیشنهاد کلمه کلیدی',
			'slug'      => 'پیشنهاد نامک (URL)',
			'alts'      => 'متن alt تصاویر',
			'rewrite'   => 'بازنویسی محتوا',
		);
	}

	public static function settings() {
		$o = get_option( self::OPT );
		return wp_parse_args( is_array( $o ) ? $o : array(), array( 'daily_max' => 0, 'cache_hours' => 0, 'extra' => array() ) );
	}

	/** Admin's extra instructions for one task ('' if none). */
	public static function extra( $task ) {
		$s = self::settings();
		$t = isset( $s['extra'][ $task ] ) ? trim( (string) $s['extra'][ $task ] ) : '';
		return '' === $t ? '' : "\nAdditional instructions from the site owner (follow them unless they conflict with the required JSON format or with honesty):\n" . $t;
	}

	/* ------------------------------------------------------------ Counting */

	public static function record( $provider, $error, $tokens_in = 0, $tokens_out = 0 ) {
		$log = get_option( self::LOG );
		$log = is_array( $log ) ? $log : array();
		$day = gmdate( 'Y-m-d' );
		$row = isset( $log[ $day ][ $provider ] ) ? $log[ $day ][ $provider ] : array( 0, 0, 0, 0 );
		$row[0]++;
		$row[1] += $error ? 1 : 0;
		$row[2] += (int) $tokens_in;
		$row[3] += (int) $tokens_out;
		$log[ $day ][ $provider ] = $row;
		ksort( $log );
		$log = array_slice( $log, -self::DAYS, null, true );
		update_option( self::LOG, $log, false );
	}

	/** Requests made today (all services). */
	public static function today() {
		$log = get_option( self::LOG );
		$n   = 0;
		foreach ( isset( $log[ gmdate( 'Y-m-d' ) ] ) ? $log[ gmdate( 'Y-m-d' ) ] : array() as $r ) {
			$n += $r[0];
		}
		return $n;
	}

	/** @return true|WP_Error */
	public static function allowed() {
		$max = (int) self::settings()['daily_max'];
		if ( $max > 0 && self::today() >= $max ) {
			return new WP_Error( 'ssai_ai_limit', sprintf( 'سقف روزانه درخواست‌های هوش مصنوعی (%s) که در تنظیمات گذاشته‌اید پر شده است؛ فردا دوباره امتحان کنید یا سقف را بیشتر کنید.', number_format_i18n( $max ) ) );
		}
		return true;
	}

	/** Totals per service for the last N days: provider => [requests, errors, in, out]. */
	public static function totals( $days = 30 ) {
		$log  = get_option( self::LOG );
		$from = gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS );
		$out  = array();
		foreach ( is_array( $log ) ? $log : array() as $day => $rows ) {
			if ( $day < $from ) {
				continue;
			}
			foreach ( $rows as $p => $r ) {
				$cur       = isset( $out[ $p ] ) ? $out[ $p ] : array( 0, 0, 0, 0 );
				$out[ $p ] = array( $cur[0] + $r[0], $cur[1] + $r[1], $cur[2] + $r[2], $cur[3] + $r[3] );
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------ Cache */

	private static function key( $system, $user, $json ) {
		$chain = wp_list_pluck( SSAI_Settings::chain(), 'model' );
		return 'ssai_aic_' . md5( implode( '|', $chain ) . "\0" . $system . "\0" . $user . "\0" . ( $json ? 1 : 0 ) );
	}

	public static function cached( $system, $user, $json ) {
		if ( ! (int) self::settings()['cache_hours'] ) {
			return null;
		}
		$c = get_transient( self::key( $system, $user, $json ) );
		return is_string( $c ) ? $c : null;
	}

	public static function store( $system, $user, $json, $text ) {
		$h = (int) self::settings()['cache_hours'];
		if ( $h > 0 ) {
			set_transient( self::key( $system, $user, $json ), (string) $text, $h * HOUR_IN_SECONDS );
		}
	}

	/** Token counts from a provider's response body: [ in, out ]. */
	public static function tokens( $data ) {
		if ( isset( $data['usage'] ) ) {
			return array( (int) ( isset( $data['usage']['prompt_tokens'] ) ? $data['usage']['prompt_tokens'] : 0 ), (int) ( isset( $data['usage']['completion_tokens'] ) ? $data['usage']['completion_tokens'] : 0 ) );
		}
		if ( isset( $data['usageMetadata'] ) ) {
			return array( (int) ( isset( $data['usageMetadata']['promptTokenCount'] ) ? $data['usageMetadata']['promptTokenCount'] : 0 ), (int) ( isset( $data['usageMetadata']['candidatesTokenCount'] ) ? $data['usageMetadata']['candidatesTokenCount'] : 0 ) );
		}
		return array( 0, 0 );
	}
}
