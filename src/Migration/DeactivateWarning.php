<?php

declare( strict_types=1 );

namespace RebelCode\Harbormaster\Migration;

defined( 'ABSPATH' ) || exit;

interface DeactivateWarning {

	/**
	 * What else switching the plugin off takes with it, shown beside the
	 * Deactivate button and in its confirmation.
	 */
	public function deactivate_warning(): string;
}
