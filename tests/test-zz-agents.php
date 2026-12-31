<?php
// AI agents (Abilities API): definitions are read-only except the proposal, all exposed to MCP.
require_once SSAI_DIR . 'includes/class-ssai-agents.php';
$defs = SSAI_Agents::definitions();
eq( array( 'smart-seo-ai/get-page-seo', 'smart-seo-ai/list-pages', 'smart-seo-ai/site-summary', 'smart-seo-ai/propose-change' ), array_keys( $defs ), 'agent abilities defined' );
foreach ( $defs as $n => $d ) {
	ok( ! empty( $d['meta']['mcp']['public'] ) && ! empty( $d['meta']['show_in_rest'] ) && is_callable( $d['execute_callback'] ) && is_callable( $d['permission_callback'] ), $n . ' exposed to MCP/REST with callbacks' );
}
ok( $defs['smart-seo-ai/get-page-seo']['meta']['annotations']['readonly'] && ! $defs['smart-seo-ai/propose-change']['meta']['annotations']['readonly'], 'only the proposal is not read-only' );
eq( array( 'seo_title', 'meta_description', 'focus_keyword' ), $defs['smart-seo-ai/propose-change']['input_schema']['properties']['field']['enum'], 'agents may only propose title, meta and keyword' );
