<?php
require_once SSAI_DIR . 'includes/class-ssai-ai-usage.php';
delete_option( SSAI_AI_Usage::LOG );
SSAI_AI_Usage::record( 'gemini', false, 100, 50 );
SSAI_AI_Usage::record( 'gemini', true );
SSAI_AI_Usage::record( 'groq', false, 10, 5 );
eq( SSAI_AI_Usage::today(), 3, 'requests counted' );
$t = SSAI_AI_Usage::totals( 30 );
eq( $t['gemini'], array( 2, 1, 100, 50 ), 'per-service totals' );
update_option( SSAI_AI_Usage::OPT, array( 'daily_max' => 3, 'extra' => array( 'meta' => 'لحن رسمی' ) ) );
ok( is_wp_error( SSAI_AI_Usage::allowed() ), 'daily limit enforced' );
ok( false !== strpos( SSAI_AI_Usage::extra( 'meta' ), 'لحن رسمی' ), 'task instructions added' );
eq( SSAI_AI_Usage::extra( 'slug' ), '', 'no text for empty task' );
eq( SSAI_AI_Usage::tokens( array( 'usageMetadata' => array( 'promptTokenCount' => 7, 'candidatesTokenCount' => 3 ) ) ), array( 7, 3 ), 'Gemini tokens' );
eq( SSAI_AI_Usage::tokens( array( 'usage' => array( 'prompt_tokens' => 9, 'completion_tokens' => 4 ) ) ), array( 9, 4 ), 'OpenAI-style tokens' );
delete_option( SSAI_AI_Usage::OPT );
