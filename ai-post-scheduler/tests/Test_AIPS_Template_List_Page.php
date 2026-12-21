<?php
/** Studio template list regression coverage. */
class Test_AIPS_Template_List_Page extends WP_UnitTestCase {
	public function test_filters_apply_before_pagination_and_clamp_after_removals(): void {
		$rows = array();
		foreach (range(1, 51) as $id) {
			$rows[] = (object) array(
				'id' => $id,
				'name' => 'Template ' . $id,
				'is_active' => $id < 51,
				'post_category' => 51 === $id ? '7' : '',
			);
		}
		$filters = array('category' => 0, 'campaign' => 0, 'status' => '', 'search' => '');
		$categories = array(7 => 'Travel');
		$campaigns = array(2 => (object) array('name' => 'Summer'));
		$mappings = array(51 => array(2));
		$get = static function ($options, $page) use ($rows, $categories, $campaigns, $mappings, $filters) {
			return AIPS_Templates::list_page($rows, $categories, $campaigns, $mappings, $options + $filters, $page);
		};
		$this->assertCount(50, $get(array(), 1)[0]);
		$this->assertSame(array(array($rows[50]), 51, 2, 2), $get(array(), 3));
		foreach (array('travel', 'SUMMER', 'template 51') as $term) {
			$this->assertSame(array(array($rows[50]), 1, 1, 1), $get(array('search' => $term), 2));
		}
		$this->assertSame(array(), $get(array('category' => 7, 'status' => 'active'), 1)[0]);
		$this->assertSame(array($rows[50]), $get(array('campaign' => 2, 'status' => 'inactive'), 1)[0]);
	}
}
