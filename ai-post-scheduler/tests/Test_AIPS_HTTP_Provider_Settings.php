<?php
/**
 * Tests for the settings behind the direct HTTP AI providers: the encrypted
 * API key sanitizer, the masked secret field, and the provider/base URL
 * sanitizers.
 *
 * @package AI_Post_Scheduler
 * @subpackage Tests
 */

class Test_AIPS_HTTP_Provider_Settings extends WP_UnitTestCase {

	public function tearDown(): void {
		delete_option('aips_openai_api_key');
		AIPS_Config::get_instance()->flush_option_cache();
		AIPS_Secret_Encryption::reset_cleared_state();
		AIPS_Settings_Registry::reset();
		parent::tearDown();
	}

	private function sanitize_key_option($value) {
		return AIPS_Settings_Registry::instance()->get_definition('aips_openai_api_key')->sanitize($value);
	}

	public function test_new_key_is_stored_encrypted() {
		$stored = $this->sanitize_key_option('  sk-new-key-9876  ');

		$this->assertTrue(AIPS_Secret_Encryption::is_encrypted($stored));
		$this->assertSame('sk-new-key-9876', AIPS_Secret_Encryption::decrypt($stored));
	}

	public function test_empty_submission_keeps_stored_key() {
		$existing = AIPS_Secret_Encryption::encrypt('sk-existing');
		update_option('aips_openai_api_key', $existing);
		AIPS_Config::get_instance()->flush_option_cache();

		$this->assertSame($existing, $this->sanitize_key_option(''));
	}

	public function test_encrypted_value_passes_through_repeated_sanitizing() {
		$first  = $this->sanitize_key_option('sk-twice');
		$second = $this->sanitize_key_option($first);

		$this->assertSame($first, $second);
	}

	public function test_clear_sentinel_removes_key_across_sanitize_passes() {
		update_option('aips_openai_api_key', AIPS_Secret_Encryption::encrypt('sk-existing'));
		AIPS_Config::get_instance()->flush_option_cache();

		$first = $this->sanitize_key_option(AIPS_Secret_Encryption::CLEAR_SENTINEL);
		// sanitize_option() and update_option() run the sanitizer again on ''.
		$second = $this->sanitize_key_option($first);

		$this->assertSame('', $first);
		$this->assertSame('', $second);
	}

	public function test_secret_field_never_renders_the_stored_key() {
		$stored = AIPS_Secret_Encryption::encrypt('sk-secret-abcd');
		$def    = AIPS_Settings_Registry::instance()->get_definition('aips_openai_api_key');
		$html   = (new AIPS_Settings_Form_Renderer())->render_secret($def, $stored);

		$this->assertStringNotContainsString('sk-secret-abcd', $html);
		$this->assertStringNotContainsString($stored, $html);
		$this->assertStringContainsString('value=""', $html);
		$this->assertStringContainsString('ends in abcd', $html);
		$this->assertStringContainsString('aips-secret-clear', $html);
		$this->assertStringContainsString(AIPS_Secret_Encryption::CLEAR_SENTINEL, $html);
	}

	public function test_unmasked_secret_field_is_unchanged() {
		$def  = AIPS_Settings_Registry::instance()->get_definition('aips_unsplash_access_key');
		$html = (new AIPS_Settings_Form_Renderer())->render_secret($def, 'unsplash-key');

		$this->assertStringContainsString('value="unsplash-key"', $html);
		$this->assertStringNotContainsString('aips-secret-clear', $html);
	}

	public function test_provider_setting_rejects_unknown_ids() {
		$def = AIPS_Settings_Registry::instance()->get_definition('aips_ai_provider');

		$this->assertSame('openai', $def->sanitize('openai'));
		$this->assertSame('gemini', $def->sanitize('gemini'));
		$this->assertSame('', $def->sanitize(''));
		$this->assertSame('', $def->sanitize('not_a_provider'));
	}

	public function test_base_url_sanitizer() {
		$def = AIPS_Settings_Registry::instance()->get_definition('aips_openai_base_url');

		$this->assertSame('https://openrouter.ai/api/v1', $def->sanitize('https://openrouter.ai/api/v1/'));
		$this->assertSame(AIPS_OpenAI_AI_Provider::DEFAULT_BASE_URL, $def->sanitize(''));
		$this->assertSame(AIPS_OpenAI_AI_Provider::DEFAULT_BASE_URL, $def->sanitize('javascript:alert(1)'));
	}

	public function test_image_size_sanitizer_allows_listed_sizes_only() {
		$def = AIPS_Settings_Registry::instance()->get_definition('aips_openai_image_size');

		$this->assertSame('1024x1536', $def->sanitize('1024x1536'));
		$this->assertSame('auto', $def->sanitize('auto'));
		$this->assertSame(AIPS_OpenAI_AI_Provider::DEFAULT_IMAGE_SIZE, $def->sanitize('4096x4096'));
	}

	public function test_direct_providers_are_listed_as_embeddings_providers_when_configured() {
		AIPS_Config::get_instance()->set_option('aips_openai_api_key', AIPS_Secret_Encryption::encrypt('sk-test'));
		AIPS_AI_Provider_Factory::reset_cache();

		$options = AIPS_Settings_Registry::instance()->get_definition('aips_embeddings_provider')->get_control_options();
		$choices = call_user_func($options['options']);

		$this->assertArrayHasKey('openai', $choices);
		$this->assertArrayNotHasKey('gemini', $choices);
		AIPS_AI_Provider_Factory::reset_cache();
	}
}
