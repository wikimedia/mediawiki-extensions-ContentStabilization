<?php

namespace MediaWiki\Extension\ContentStabilization\Tests\Maintenance;

use MediaWiki\Extension\ContentStabilization\StableView;

/**
 * @group Database
 * @covers \BatchStabilize
 */
class BatchStabilizeFreezeTest extends BatchStabilizeTestBase {

	protected function getInclusionMode(): ?string {
		return null;
	}

	protected function getEnabledNamespaces(): array {
		return [ NS_MAIN ];
	}

	protected function shouldAllowFirstUnstable(): bool {
		return false;
	}

	protected function getStateAfterResourceChange(): string {
		return StableView::STATE_IMPLICIT_UNSTABLE;
	}
}
