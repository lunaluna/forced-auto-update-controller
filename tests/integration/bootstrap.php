<?php
/**
 * 統合テスト(本物の WordPress を読み込むテスト)用の PHPUnit bootstrap.
 *
 * 既存の単体テスト(tests/bootstrap.php)は WordPress の関数を stub で置き換えているため、
 * WordPress コアの版が変わっても結果が変わらない. こちらは wp-env の tests-cli コンテナで
 * 本物のコアとテストスイートを読み込み、コアの自動更新の判定に本プラグインが効いているかを確かめる.
 *
 * stub と本物の関数が二重に定義されて壊れるのを避けるため、単体テストとは別の設定ファイル
 * (phpunit-integration.xml.dist)・別のプロセスで実行する.
 *
 * 実行方法:
 *   npm run core-compat -- all 7.2-RC4   (wp-env の起動から停止まで)
 *   CI では l2d-wp-github-update-lib の plugin-core-compat.yml が実行する.
 *
 * @package ForcedAutoUpdateController
 */

// wp-env の tests-cli コンテナでは WP_TESTS_DIR が設定済み(/wordpress-phpunit).
// このテストは wp-env の中でだけ動かす前提なので、ほかの探し方は用意しない.
$fauc_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $fauc_tests_dir || ! file_exists( "{$fauc_tests_dir}/includes/functions.php" ) ) {
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI 実行時のみの診断メッセージであり HTML 出力ではない.
	echo 'WordPress のテストスイートが見つかりません. wp-env の tests-cli で実行してください(npm run core-compat -- all <版>).' . PHP_EOL;
	exit( 1 );
}

require_once "{$fauc_tests_dir}/includes/functions.php";

/**
 * プラグイン本体を読み込む.
 *
 * @return void
 */
function fauc_integration_load_plugin() {
	require dirname( __DIR__, 2 ) . '/forced-auto-update-controller.php';
}

// プラグインの読み込みより前にアップデーターを止め、テスト中に GitHub へ通信させない.
// フィルター名は同梱の lib/l2d-updater の class-l2d-github-updater.php にある.
tests_add_filter( 'l2dwpghul_updater_enabled', '__return_false' );
tests_add_filter( 'muplugins_loaded', 'fauc_integration_load_plugin' );

require "{$fauc_tests_dir}/includes/bootstrap.php";
