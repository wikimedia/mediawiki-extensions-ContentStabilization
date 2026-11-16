<?php

namespace MediaWiki\Extension\ContentStabilization\Tests\Maintenance;

use MediaWiki\Extension\ContentStabilization\StableView;
use MediaWiki\Title\Title;

/**
 * @group Database
 * @covers \BatchStabilize
 */
class BatchStabilizeStableTest extends BatchStabilizeTestBase {

	/** @var Title Resource in a namespace without approval (behaves like freeze) */
	private Title $notEnabledPage;

	protected function setUp(): void {
		parent::setUp();
		$res = $this->insertPage( 'Help:Inclusion', 'H1' );
		$this->notEnabledPage = $res['title'];
	}

	protected function getInclusionMode(): ?string {
		return 'stable';
	}

	protected function getEnabledNamespaces(): array {
		return [ NS_MAIN, NS_TEMPLATE ];
	}

	protected function shouldAllowFirstUnstable(): bool {
		return true;
	}

	protected function approvePage(): void {
		$this->editPage( $this->pageToTest, 'V1{{Help:Inclusion}}' );
		$this->stabilize( $this->pageToTest );
	}

	protected function changeResource(): void {
		$this->editPage( $this->notEnabledPage, 'H2' );
	}

	protected function getStateAfterResourceChange(): string {
		return StableView::STATE_IMPLICIT_UNSTABLE;
	}

	/**
	 * In an approval-enabled namespace the page follows the approved version
	 * of the resource, so it never becomes an implicit draft.
	 */
	public function testPageFollowsApprovedResource() {
		$this->stabilize( $this->templatePage );
		$this->stabilize( $this->pageToTest );
		$this->editPage( $this->templatePage, 'T2' );
		$this->stabilize( $this->templatePage );

		$this->assertSame( StableView::STATE_STABLE, $this->getState() );
	}
}
