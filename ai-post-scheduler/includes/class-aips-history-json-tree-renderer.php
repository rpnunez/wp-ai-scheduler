<?php
// @codeCoverageIgnoreStart
if (!defined('ABSPATH')) {
	exit;
}
// @codeCoverageIgnoreEnd

/**
 * Renders structured History log details as a collapsible, escaped HTML tree.
 */
class AIPS_History_Json_Tree_Renderer {
	/**
	 * Render a JSON tree block for the structured details viewer.
	 *
	 * @param mixed       $value JSON-compatible value.
	 * @param string|null $label Optional key label.
	 * @param int         $depth Current nesting depth.
	 * @return string
	 */
	public function render($value, $label = null, $depth = 0) {
		$label_html = $label !== null
			? '<span class="aips-json-key">' . esc_html((string) $label) . '</span>: '
			: '';

		if (!is_array($value)) {
			return '<div class="aips-json-leaf">' . $label_html . $this->render_scalar($value) . '</div>';
		}

		if (empty($value)) {
			$is_list = array_values($value) === $value;
			return '<div class="aips-json-leaf">' . $label_html . '<span class="aips-json-value aips-json-value-empty">' . ($is_list ? '[]' : '{}') . '</span></div>';
		}

		$is_list = array_values($value) === $value;
		$summary = '<span class="aips-json-summary-label">' . $label_html . '</span>'
			. '<span class="aips-json-meta">' . ($is_list ? 'Array[' . count($value) . ']' : 'Object{' . count($value) . '}') . '</span>';

		$html = '<details class="aips-json-node"' . ($depth <= 1 ? ' open' : '') . '>';
		$html .= '<summary class="aips-json-summary">' . $summary . '</summary>';
		$html .= '<div class="aips-json-children">';

		foreach ($value as $child_key => $child_value) {
			$html .= $this->render($child_value, $child_key, $depth + 1);
		}

		$html .= '</div></details>';

		return $html;
	}

	/**
	 * Render one scalar JSON value with semantic styling.
	 *
	 * @param mixed $value Scalar value.
	 * @return string
	 */
	private function render_scalar($value) {
		if ($value === null) {
			return '<span class="aips-json-value aips-json-value-null">null</span>';
		}

		if (is_string($value)) {
			return '<span class="aips-json-value aips-json-value-string">"' . AIPS_History_Display_Format::multiline_text($value) . '"</span>';
		}

		if (is_bool($value)) {
			return '<span class="aips-json-value aips-json-value-boolean">' . esc_html($value ? 'true' : 'false') . '</span>';
		}

		if (is_numeric($value)) {
			return '<span class="aips-json-value aips-json-value-number">' . esc_html((string) $value) . '</span>';
		}

		return '<span class="aips-json-value">' . esc_html((string) $value) . '</span>';
	}
}
