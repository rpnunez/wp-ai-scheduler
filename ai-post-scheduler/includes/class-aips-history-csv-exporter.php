<?php
/**
 * History CSV Exporter
 *
 * Writes History rows as CSV: a UTF-8 byte order mark for Excel, a header row
 * and one row per history item. Cells that a spreadsheet would read as a
 * formula are neutralized.
 *
 * @package AI_Post_Scheduler
 * @since 3.10.0
 */

// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Class AIPS_History_Csv_Exporter
 */
class AIPS_History_Csv_Exporter {

	/**
	 * File name for a new export, stamped with the current time.
	 *
	 * @return string
	 */
	public function get_filename(): string {
		return sanitize_file_name('aips-history-export-' . AIPS_DateTime::now()->toDisplay('Y-m-d-H-i-s') . '.csv');
	}

	/**
	 * Write the CSV to an open stream.
	 *
	 * @param resource $handle Writable stream, such as php://output.
	 * @param array    $items  History row objects from AIPS_History_Repository::get_history().
	 * @return void
	 */
	public function write($handle, array $items): void {
		// Add BOM for Excel compatibility
		fprintf($handle, chr(0xEF) . chr(0xBB) . chr(0xBF));

		fputcsv($handle, array(
			'ID',
			'Date',
			'Title',
			'Status',
			'History Type',
			'Post ID',
			'Error Message',
		));

		foreach ($items as $item) {
			fputcsv($handle, $this->build_row($item));
		}
	}

	/**
	 * Build the CSV cells for one history row.
	 *
	 * @param object $item History row object.
	 * @return array
	 */
	public function build_row($item): array {
		return array(
			$item->id,
			$item->created_at,
			$this->sanitize_cell($item->generated_title),
			isset($item->effective_status) ? $item->effective_status : $item->status,
			$this->sanitize_cell(AIPS_History_Labels::get_creation_method_label((string) $item->creation_method)),
			$item->post_id,
			$this->sanitize_cell($item->error_message),
		);
	}

	/**
	 * Neutralize a cell that a spreadsheet would run as a formula.
	 *
	 * Values starting with =, +, -, @, tab or carriage return get a leading
	 * single quote.
	 *
	 * @param mixed $value Cell value.
	 * @return mixed
	 */
	public function sanitize_cell($value) {
		if (empty($value)) {
			return $value;
		}

		$value = (string) $value;

		$first_char = substr($value, 0, 1);
		if (in_array($first_char, array('=', '+', '-', '@', "\t", "\r"), true)) {
			return "'" . $value;
		}

		return $value;
	}
}
