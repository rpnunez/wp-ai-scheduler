<?php

class Test_AIPS_Related_Posts_Frontend extends WP_UnitTestCase {

	public function test_block_inherits_shortcode_settings_and_preserves_overrides(): void {
		global $post, $shortcode_tags;
		$previous_post = $post;
		$previous_tags = $shortcode_tags;
		$name          = 'aips/related-posts';
		$registry      = WP_Block_Type_Registry::get_instance();
		$previous      = $registry->get_registered($name);
		if ($previous) {
			$registry->unregister($name);
		}

		try {
			$post = self::factory()->post->create_and_get();
			$config = $this->createMock(AIPS_Config::class);
			$config->method('get_option')->willReturnCallback(static function ($key, $fallback) {
				$options = array(
					'aips_related_posts_enabled'         => '1',
					'aips_related_posts_count'           => '7',
					'aips_related_posts_heading'         => 'Read more',
					'aips_related_posts_layout'          => 'list',
					'aips_related_posts_show_thumbnails' => '0',
					'aips_related_posts_show_excerpts'   => '1',
				);
				return $options[$key] ?? $fallback;
			});
			$service = $this->createMock(AIPS_Related_Posts_Service::class);
			$service->method('render_related_posts_html')->willReturnCallback(static function ($id, $args) {
				unset($args['id'], $args['class']);
				return wp_json_encode($args);
			});
			$frontend = new AIPS_Related_Posts_Frontend($service, $config);
			$frontend->register_block();
			$block = $registry->get_registered($name);

			$defaults = array(
				'count'           => 7,
				'heading'         => 'Read more',
				'layout'          => 'list',
				'show_thumbnails' => false,
				'show_excerpts'   => true,
			);
			$this->assertSame($defaults, json_decode($frontend->render_shortcode(array()), true));
			$this->assertSame($defaults, json_decode($block->render(array()), true));

			$overrides = array(
				'count'          => 4,
				'heading'        => '',
				'layout'         => 'grid',
				'showThumbnails' => true,
				'showExcerpts'   => false,
			);
			$this->assertSame(array(
				'count'           => 4,
				'heading'         => '',
				'layout'          => 'grid',
				'show_thumbnails' => true,
				'show_excerpts'   => false,
			), json_decode($block->render($overrides), true));

			// Partial override preserves remaining settings defaults and clamps count >= 1.
			$this->assertSame(array(
				'count'           => 1,
				'heading'         => 'Read more',
				'layout'          => 'list',
				'show_thumbnails' => false,
				'show_excerpts'   => false,
			), json_decode($block->render(array('count' => 0, 'showExcerpts' => 'false')), true));

			// Lazy service resolution when instantiated without $service (boot_common() path).
			$container = AIPS_Container::get_instance();
			$container->singleton(AIPS_Related_Posts_Service::class, static function () use ($service) {
				return $service;
			});
			$lazy_frontend = new AIPS_Related_Posts_Frontend(null, $config);
			$this->assertSame($defaults, json_decode($lazy_frontend->render_block(array()), true));

			// Disabled setting suppresses block output via $this->config.
			$disabled_config = $this->createMock(AIPS_Config::class);
			$disabled_config->method('get_option')->willReturnCallback(static function ($key, $fallback) {
				if ('aips_related_posts_enabled' === $key) {
					return '0';
				}
				return $fallback;
			});
			$disabled_frontend = new AIPS_Related_Posts_Frontend($service, $disabled_config);
			$this->assertSame('', $disabled_frontend->render_block(array()));
		} finally {
			$post = $previous_post;
			$shortcode_tags = $previous_tags;
			if ($registry->is_registered($name)) {
				$registry->unregister($name);
			}
			if ($previous) {
				$registry->register($previous);
			}
		}
	}
}
