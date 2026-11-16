<?php

namespace MediaWiki\Extension\ContentStabilization\Tests\Maintenance;

use MediaWiki\Extension\ContentStabilization\StableView;

/**
 * @group Database
 * @covers \BatchStabilize
 */
class BatchStabilizeCurrentTest extends BatchStabilizeTestBase {

	protected function getInclusionMode(): ?string {
		return 'current';
	}

	protected function getEnabledNamespaces(): array {
		return [ NS_MAIN ];
	}

	protected function shouldAllowFirstUnstable(): bool {
		return true;
	}

	protected function getStateAfterResourceChange(): string {
		return StableView::STATE_STABLE;
	}
}
