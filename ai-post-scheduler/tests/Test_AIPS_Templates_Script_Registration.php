<?php
/**
 * Test AIPS_Admin_Assets::register_templates_script()
 *
 * templates.js is a shim over wp.template, so every registration of the
 * aips-templates-script handle must depend on wp-util (Underscore).
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_Templates_Script_Registration extends WP_UnitTestCase {

	/**
	 * @var WP_Scripts|null
	 */
	private $saved_scripts;

	public function setUp(): void {
		parent::setUp();
		$this->saved_scripts   = isset($GLOBALS['wp_scripts']) ? $GLOBALS['wp_scripts'] : null;
		$GLOBALS['wp_scripts'] = new WP_Scripts();
	}

	public function tearDown(): void {
		$GLOBALS['wp_scripts'] = $this->saved_scripts;
		parent::tearDown();
	}

	public function test_registers_templates_script_with_wp_util_dependency() {
		AIPS_Admin_Assets::register_templates_script();

		$script = wp_scripts()->query('aips-templates-script', 'registered');

		$this->assertNotFalse($script);
		$this->assertStringEndsWith('assets/js/templates.js', $script->src);
		$this->assertContains('jquery', $script->deps);
		$this->assertContains('wp-util', $script->deps);
	}

	public function test_adds_wp_util_to_an_existing_registration_without_it() {
		wp_register_script('aips-templates-script', AIPS_PLUGIN_URL . 'assets/js/templates.js', array('jquery'), AIPS_VERSION, true);

		AIPS_Admin_Assets::register_templates_script();
		AIPS_Admin_Assets::register_templates_script();

		$deps = wp_scripts()->query('aips-templates-script', 'registered')->deps;

		$this->assertContains('wp-util', $deps);
		$this->assertSame(1, count(array_keys($deps, 'wp-util', true)), 'wp-util is added only once');
	}

	public function test_no_plugin_file_registers_templates_js_directly() {
		$offenders = array();
		$iterator  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(AIPS_PLUGIN_DIR . 'includes', FilesystemIterator::SKIP_DOTS));

		foreach ($iterator as $file) {
			if ('php' !== $file->getExtension()) {
				continue;
			}
			$source = file_get_contents($file->getPathname());
			if (preg_match("/wp_(?:register|enqueue)_script\(\s*'aips-templates-script'\s*,/", $source)) {
				$offenders[] = str_replace(AIPS_PLUGIN_DIR, '', $file->getPathname());
			}
		}

		$this->assertSame(array(), $offenders, 'Load templates.js through AIPS_Admin_Assets::register_templates_script() so it always gets wp-util.');
	}
}
