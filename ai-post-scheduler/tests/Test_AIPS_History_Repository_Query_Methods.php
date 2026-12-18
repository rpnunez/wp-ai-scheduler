<?php

/**
 * Class Test_AIPS_History_Repository_Query_Methods
 *
 * Tests for the history grid query methods on AIPS_History_Repository.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_History_Repository_Query_Methods extends WP_UnitTestCase {

    private $repository;

    public function setUp(): void {
        parent::setUp();
        $this->repository = AIPS_History_Repository::instance();
    }

    public function test_get_auxiliary_creation_methods_is_private_on_repository() {
        $reflection = new ReflectionClass(AIPS_History_Repository::class);
        $method = $reflection->getMethod('get_auxiliary_creation_methods');
        $this->assertTrue($method->isPrivate());

        $method->setAccessible(true);
        $methods = $method->invoke($this->repository);

        $this->assertIsArray($methods);
        $this->assertContains('schedule_lifecycle', $methods);
        $this->assertContains('template_lifecycle', $methods);
    }

    public function test_get_history_returns_expected_structure() {
        $result = $this->repository->get_history();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('items', $result);
        $this->assertArrayHasKey('total', $result);
        $this->assertArrayHasKey('pages', $result);
        $this->assertArrayHasKey('current_page', $result);
    }

    public function test_get_partial_generations_returns_expected_structure() {
        $result = $this->repository->get_partial_generations();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('items', $result);
        $this->assertArrayHasKey('total', $result);
        $this->assertArrayHasKey('pages', $result);
        $this->assertArrayHasKey('current_page', $result);
    }
}
