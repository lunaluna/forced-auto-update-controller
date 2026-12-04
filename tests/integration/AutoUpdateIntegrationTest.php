<?php
/**
 * 本物の WordPress コアの自動更新の判定に、本プラグインが効いているかを確かめる統合テスト.
 *
 * 単体テスト(tests/*Test.php)はフィルターのコールバックを直接呼ぶ. こちらはコアの関数
 * (WP_Automatic_Updater::should_update() など)を呼び、コアが本プラグインのフィルターを
 * 想定どおりの引数・順番で呼んでいるかまで確かめる. 新しいコアでフックの呼び方が変わったときに
 * 気づくためのテスト.
 *
 * 状態の組み合わせと期待する結果(home は https://example.com、
 * 「WP_ENVIRONMENT_TYPE を無視する」は ON にして、テスト環境の環境種別に左右されないようにする):
 *
 * | ドメインパターン | 対象                                    | 期待する結果                         |
 * |------------------|-----------------------------------------|--------------------------------------|
 * | 未設定           | is_vcs_checkout(他のフィルターで true) | true(介入しない)                   |
 * | 一致             | is_vcs_checkout(他のフィルターで true) | false(VCS 管理下でも自動更新を許可) |
 * | 不一致           | is_vcs_checkout(他のフィルターで true) | true(介入しない)                   |
 * | 未設定           | should_update plugin(個別トグル OFF)   | false(コアの既定のまま)             |
 * | 未設定           | should_update plugin(個別トグル ON)    | true(コアの既定のまま)              |
 * | 一致             | should_update plugin(個別トグル OFF)   | true(除外リスト以外を強制 ON)       |
 * | 一致             | should_update plugin(除外リストに入れる)| false                                |
 * | 不一致           | should_update plugin(個別トグル ON)    | false                                |
 * | 一致             | should_update theme                     | true                                 |
 * | 不一致           | should_update theme                     | false                                |
 * | 一致             | should_update core(メジャー・major 設定 enabled)  | true                       |
 * | 一致             | should_update core(メジャー・major 設定 disabled) | false                      |
 * | 不一致           | should_update core(メジャー・major 設定 enabled)  | false                      |
 * | 未設定 / 一致 / 不一致 | wp_is_auto_update_enabled_for_type    | true / true / false                  |
 * | 一致 / 不一致    | get_site_option( auto_update_core_minor )(DB は disabled) | enabled / disabled |
 * | 一致 / 不一致    | wp_get_update_data(通知の非表示 ON・コア更新あり) | コアの件数 0 / 1           |
 * | 一致 / 不一致    | Site Health のテスト(通知の非表示 ON)  | good / critical                      |
 *
 * コアのマイナー更新は、テスト対象のコアが RC などのプレリリース版だと本プラグインの
 * X.Y の比較(is_core_major_update)でメジャー扱いになるため、ここでは扱わない(単体テストで確認する).
 *
 * @package ForcedAutoUpdateController
 */

/**
 * コアの自動更新の判定との統合テスト.
 */
class FAUC_Integration_Auto_Update_Test extends WP_UnitTestCase {

	/**
	 * 本プラグインの設定のオプション名(DB 上のキーのベース).
	 *
	 * @var string
	 */
	const OPTION = 'FAUC_forced_auto_update_domain';

	/**
	 * 判定に使う home の URL. パターンが「一致」の状態はこのホストを指定する.
	 *
	 * @var string
	 */
	const HOME = 'https://example.com';

	/**
	 * テスト用のプラグインの更新情報(wp.org の hello-dolly を想定).
	 *
	 * @var string
	 */
	const PLUGIN_FILE = 'hello-dolly/hello.php';

	/**
	 * 自動更新の判定を行うコアのクラス.
	 *
	 * @var WP_Automatic_Updater
	 */
	private $updater;

	/**
	 * 各テストの前に、コアの管理画面側のファイルを読み込み、本プラグインの判定結果のキャッシュを消す.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		// should_update() とその中で使う関数は管理画面側のファイルにある.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$this->updater = new WP_Automatic_Updater();

		// WordPress のテストスイートは bootstrap で automatic_updater_disabled を __return_true にして
		// 自動更新を全体で止めている(tests/phpunit/includes/bootstrap.php). コア自身の should_update() の
		// テスト(tests/admin/wpAutomaticUpdaterShouldUpdate.php)と同じく、ここで有効に戻す.
		add_filter( 'automatic_updater_disabled', '__return_false' );

		// wp-env は WP_HOME を定義しており、コアの _config_wp_home(option_home フィルター)が
		// get_option( 'home' ) を WP_HOME(http://localhost:8889)に置き換える. 本プラグインのドメイン
		// パターンは TLD を含むホストしか受け付けないため、WP_HOME を定義していない本番サイトと同じ
		// 状態にして、DB の home をそのまま判定に使わせる. フックはテストごとに元に戻る.
		remove_filter( 'option_home', '_config_wp_home' );

		// テスト環境の WP_ENVIRONMENT_TYPE に左右されないよう、環境種別の判定は無視する.
		update_option( self::OPTION . '_ignore_environment_type', true );
		update_option( 'home', self::HOME );

		$this->reset_controller_cache();
	}

	/**
	 * 本プラグインのインスタンスが持つ判定結果のキャッシュ(control_status_cache)を消す.
	 *
	 * 本プラグインは判定結果をインスタンスにメモ化し、インスタンスはグローバルに保持していない.
	 * そこで、登録済みのフィルターのコールバックからインスタンスを取り出し、Reflection で消す.
	 * オプションを変えたあとに必ず呼ぶ.
	 *
	 * @return void
	 */
	private function reset_controller_cache() {
		global $wp_filter;

		$callbacks = isset( $wp_filter['auto_update_plugin'] ) ? $wp_filter['auto_update_plugin']->callbacks : array();

		foreach ( isset( $callbacks[9999] ) ? $callbacks[9999] : array() as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof FAUC_Auto_Update_Controller ) {
				$property = new ReflectionProperty( FAUC_Auto_Update_Controller::class, 'control_status_cache' );
				$property->setAccessible( true );
				$property->setValue( $callback['function'][0], null );
				return;
			}
		}

		$this->fail( 'auto_update_plugin(優先度 9999)に本プラグインのフィルターが見つかりません.' );
	}

	/**
	 * ドメインパターンを設定する(空文字は未設定).
	 *
	 * @param string $pattern ドメインパターンです.
	 * @return void
	 */
	private function set_pattern( $pattern ) {
		update_option( self::OPTION, $pattern );
		$this->reset_controller_cache();
	}

	/**
	 * プラグインの更新情報(should_update() に渡す $item)を作る.
	 *
	 * @return object
	 */
	private function plugin_item() {
		return (object) array(
			'plugin'      => self::PLUGIN_FILE,
			'slug'        => 'hello-dolly',
			'new_version' => '99.0',
		);
	}

	/**
	 * プラグインの自動更新の判定を、コアの should_update() で行う.
	 *
	 * @return bool
	 */
	private function should_update_plugin() {
		return $this->updater->should_update( 'plugin', $this->plugin_item(), WP_PLUGIN_DIR );
	}

	/**
	 * コアのメジャー更新の情報(現在の版より X が 1 つ大きい版)を作る.
	 *
	 * @return object
	 */
	private function core_major_item() {
		$parts   = explode( '.', get_bloginfo( 'version' ) );
		$version = ( (int) $parts[0] + 1 ) . '.0';

		return (object) array(
			'response'        => 'autoupdate',
			'version'         => $version,
			'current'         => $version,
			'locale'          => 'en_US',
			'php_version'     => '7.0',
			'mysql_version'   => '5.0',
			'new_files'       => false,
			'partial_version' => '',
		);
	}

	/**
	 * VCS の判定: 一致のときだけ false に上書きし、未設定・不一致では他のフィルターの結果を尊重する.
	 *
	 * @return void
	 */
	public function test_vcs_checkout_is_overridden_only_when_domain_matches() {
		// テスト環境には .git などが無いので、優先度の低いフィルターで「VCS 管理下」を作る.
		add_filter( 'automatic_updates_is_vcs_checkout', '__return_true', 10 );

		$this->set_pattern( '' );
		$this->assertTrue( $this->updater->is_vcs_checkout( WP_PLUGIN_DIR ), '未設定' );

		$this->set_pattern( 'example.com' );
		$this->assertFalse( $this->updater->is_vcs_checkout( WP_PLUGIN_DIR ), '一致' );

		$this->set_pattern( 'other.example.org' );
		$this->assertTrue( $this->updater->is_vcs_checkout( WP_PLUGIN_DIR ), '不一致' );
	}

	/**
	 * プラグインの自動更新: 未設定はコアの既定、一致は除外リスト以外を強制 ON、不一致は OFF.
	 *
	 * @return void
	 */
	public function test_should_update_plugin_follows_domain_and_exclusions() {
		$this->set_pattern( '' );
		$this->assertFalse( $this->should_update_plugin(), '未設定・個別トグル OFF はコアの既定どおり false' );

		update_site_option( 'auto_update_plugins', array( self::PLUGIN_FILE ) );
		$this->assertTrue( $this->should_update_plugin(), '未設定・個別トグル ON はコアの既定どおり true' );

		update_site_option( 'auto_update_plugins', array() );
		$this->set_pattern( 'example.com' );
		$this->assertTrue( $this->should_update_plugin(), '一致・個別トグル OFF でも強制 ON' );

		update_option( self::OPTION . '_excluded_plugins', array( self::PLUGIN_FILE ) );
		$this->assertFalse( $this->should_update_plugin(), '一致でも除外リストに入っていれば false' );

		update_option( self::OPTION . '_excluded_plugins', array() );
		update_site_option( 'auto_update_plugins', array( self::PLUGIN_FILE ) );
		$this->set_pattern( 'other.example.org' );
		$this->assertFalse( $this->should_update_plugin(), '不一致は個別トグル ON でも false' );
	}

	/**
	 * テーマの自動更新: 一致は強制 ON、不一致は OFF.
	 *
	 * @return void
	 */
	public function test_should_update_theme_follows_domain() {
		$item = (object) array(
			'theme'       => 'twentytwentyfive',
			'new_version' => '99.0',
		);

		$this->set_pattern( 'example.com' );
		$this->assertTrue( $this->updater->should_update( 'theme', $item, get_theme_root() ), '一致' );

		$this->set_pattern( 'other.example.org' );
		$this->assertFalse( $this->updater->should_update( 'theme', $item, get_theme_root() ), '不一致' );
	}

	/**
	 * コアのメジャー更新: 一致のときは auto_update_core_major の設定に従い、不一致では常に OFF.
	 *
	 * @return void
	 */
	public function test_should_update_core_major_respects_major_setting() {
		$item = $this->core_major_item();

		$this->set_pattern( 'example.com' );
		update_site_option( 'auto_update_core_major', 'enabled' );
		$this->assertTrue( $this->updater->should_update( 'core', $item, ABSPATH ), '一致・major 設定 enabled' );

		update_site_option( 'auto_update_core_major', 'disabled' );
		$this->assertFalse( $this->updater->should_update( 'core', $item, ABSPATH ), '一致・major 設定 disabled' );

		update_site_option( 'auto_update_core_major', 'enabled' );
		$this->set_pattern( 'other.example.org' );
		$this->assertFalse( $this->updater->should_update( 'core', $item, ABSPATH ), '不一致' );
	}

	/**
	 * プラグイン・テーマ一覧の自動更新の UI: 未設定はコアの既定(表示)、一致は表示、不一致は非表示.
	 *
	 * @return void
	 */
	public function test_auto_update_ui_follows_domain() {
		$this->set_pattern( '' );
		$this->assertTrue( wp_is_auto_update_enabled_for_type( 'plugin' ), '未設定・plugin' );
		$this->assertTrue( wp_is_auto_update_enabled_for_type( 'theme' ), '未設定・theme' );

		$this->set_pattern( 'example.com' );
		$this->assertTrue( wp_is_auto_update_enabled_for_type( 'plugin' ), '一致・plugin' );
		$this->assertTrue( wp_is_auto_update_enabled_for_type( 'theme' ), '一致・theme' );

		$this->set_pattern( 'other.example.org' );
		$this->assertFalse( wp_is_auto_update_enabled_for_type( 'plugin' ), '不一致・plugin' );
		$this->assertFalse( wp_is_auto_update_enabled_for_type( 'theme' ), '不一致・theme' );
	}

	/**
	 * マイナー更新の設定: 一致のときは DB の値に関わらず enabled を返す.
	 *
	 * @return void
	 */
	public function test_core_minor_option_is_forced_only_when_domain_matches() {
		update_site_option( 'auto_update_core_minor', 'disabled' );

		$this->set_pattern( 'example.com' );
		$this->assertSame( 'enabled', get_site_option( 'auto_update_core_minor' ), '一致・get_site_option' );
		$this->assertSame( 'enabled', get_option( 'auto_update_core_minor' ), '一致・get_option' );

		$this->set_pattern( 'other.example.org' );
		$this->assertSame( 'disabled', get_site_option( 'auto_update_core_minor' ), '不一致は DB の値のまま' );
	}

	/**
	 * 更新件数: 通知の非表示が ON でも、コアの更新件数を消すのは一致のときだけ.
	 *
	 * @return void
	 */
	public function test_update_count_hides_core_only_when_domain_matches() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( self::OPTION . '_hide_wp_updates', true );

		// get_core_updates() が 1 件の「upgrade」を返す状態を作る.
		set_site_transient(
			'update_core',
			(object) array(
				'updates'         => array(
					(object) array(
						'response' => 'upgrade',
						'current'  => '99.0',
						'version'  => '99.0',
						'locale'   => get_locale(),
					),
				),
				'last_checked'    => time(),
				'version_checked' => get_bloginfo( 'version' ),
			)
		);

		$this->set_pattern( 'other.example.org' );
		$this->assertSame( 1, wp_get_update_data()['counts']['wordpress'], '不一致は件数を消さない' );

		$this->set_pattern( 'example.com' );
		$this->assertSame( 0, wp_get_update_data()['counts']['wordpress'], '一致は件数を 0 にする' );
	}

	/**
	 * Site Health: テストが登録され、通知の非表示 ON で不一致なら critical になる.
	 *
	 * @return void
	 */
	public function test_site_health_reports_hidden_notifications_without_auto_updates() {
		require_once ABSPATH . 'wp-admin/includes/class-wp-site-health.php';
		update_option( self::OPTION . '_hide_wp_updates', true );

		$tests = WP_Site_Health::get_tests();
		$this->assertArrayHasKey( 'fauc_hidden_update_notifications', $tests['direct'], 'テストが登録されている' );
		$callback = $tests['direct']['fauc_hidden_update_notifications']['test'];

		$this->set_pattern( 'other.example.org' );
		$this->assertSame( 'critical', call_user_func( $callback )['status'], '不一致' );

		$this->set_pattern( 'example.com' );
		$this->assertSame( 'good', call_user_func( $callback )['status'], '一致' );
	}
}
