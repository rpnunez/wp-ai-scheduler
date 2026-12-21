<?php
/**
 * Tests for AIPS_History_Csv_Exporter.
 *
 * @package AI_Post_Scheduler
 */

class Test_AIPS_History_Csv_Exporter extends WP_UnitTestCase {

	/** @var AIPS_History_Csv_Exporter */
	private $exporter;

	public function setUp(): void {
		parent::setUp();
		$this->exporter = new AIPS_History_Csv_Exporter();
	}

	private function make_item(array $overrides = array()) {
		return (object) array_merge(array(
			'id'              => 7,
			'created_at'      => '2026-12-17 10:00:00',
			'generated_title' => 'A title',
			'status'          => 'completed',
			'creation_method' => 'scheduled',
			'post_id'         => 42,
			'error_message'   => '',
		), $overrides);
	}

	public function test_sanitize_cell_neutralizes_formula_prefixes() {
		foreach (array('=SUM(A1)', '+1', '-2', '@cmd', "\tx", "\ry") as $value) {
			$this->assertSame("'" . $value, $this->exporter->sanitize_cell($value), $value);
		}
	}

	public function test_sanitize_cell_leaves_plain_and_empty_values() {
		$this->assertSame('Plain title', $this->exporter->sanitize_cell('Plain title'));
		$this->assertSame('', $this->exporter->sanitize_cell(''));
		$this->assertNull($this->exporter->sanitize_cell(null));
		$this->assertSame('12', $this->exporter->sanitize_cell(12));
	}

	public function test_build_row_uses_label_and_effective_status() {
		$row = $this->exporter->build_row($this->make_item(array(
			'generated_title'  => '=HYPERLINK("x")',
			'effective_status' => 'stalled',
			'status'           => 'processing',
			'error_message'    => '-boom',
		)));

		$this->assertSame(7, $row[0]);
		$this->assertSame('2026-12-17 10:00:00', $row[1]);
		$this->assertSame('\'=HYPERLINK("x")', $row[2]);
		$this->assertSame('stalled', $row[3]);
		$this->assertSame('Scheduled', $row[4]);
		$this->assertSame(42, $row[5]);
		$this->assertSame("'-boom", $row[6]);
	}

	public function test_build_row_falls_back_to_status() {
		$row = $this->exporter->build_row($this->make_item());

		$this->assertSame('completed', $row[3]);
	}

	public function test_write_outputs_bom_header_and_rows() {
		$handle = fopen('php://memory', 'w+');
		$this->exporter->write($handle, array($this->make_item(), $this->make_item(array('id' => 8))));
		rewind($handle);
		$csv = stream_get_contents($handle);
		fclose($handle);

		$this->assertStringStartsWith(chr(0xEF) . chr(0xBB) . chr(0xBF), $csv);

		$lines = array_values(array_filter(explode("\n", substr($csv, 3))));
		$this->assertCount(3, $lines);
		$this->assertSame('ID,Date,Title,Status,"History Type","Post ID","Error Message"', $lines[0]);
		$this->assertStringStartsWith('7,', $lines[1]);
		$this->assertStringStartsWith('8,', $lines[2]);
	}

	public function test_filename_is_a_timestamped_csv() {
		$this->assertMatchesRegularExpression('/^aips-history-export-\d{4}-\d{2}-\d{2}-\d{2}-\d{2}-\d{2}\.csv$/', $this->exporter->get_filename());
	}
}
