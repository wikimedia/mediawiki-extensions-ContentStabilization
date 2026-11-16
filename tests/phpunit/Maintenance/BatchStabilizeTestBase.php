<?php

namespace MediaWiki\Extension\ContentStabilization\Tests\Maintenance;

use BatchStabilize;
use MediaWiki\Extension\ContentStabilization\StableView;
use MediaWiki\Extension\ContentStabilization\Tests\Integration\FullIntegrationBase;
use Wikimedia\TestingAccessWrapper;

/**
 * @group Database
 */
abstract class BatchStabilizeTestBase extends FullIntegrationBase {

	/**
	 * Status of the page after its resource changed (before the script runs)
	 */
	abstract protected function getStateAfterResourceChange(): string;

	/**
	 * Approve the page (and anything it needs) so that it is "stable"
	 */
	protected function approvePage(): void {
		$this->stabilize( $this->pageToTest );
	}

	/**
	 * Change the included resource in a way that matters for the current mode
	 */
	protected function changeResource(): void {
		$this->editPage( $this->templatePage, 'T2' );
	}

	protected function runScript( array $titles, array $options = [] ): string {
		require_once dirname( __DIR__, 3 ) . '/maintenance/batchStabilize.php';

		$script = TestingAccessWrapper::newFromObject( new BatchStabilize() );
		foreach ( $options as $name => $value ) {
			$script->setOption( $name, $value );
		}
		$file = $this->getNewTempFile();
		file_put_contents( $file, implode( "\n", $titles ) );
		$script->setArg( 'pages', $file );

		ob_start();
		try {
			$script->execute();
		} finally {
			$output = ob_get_clean();
		}
		$this->getServiceContainer()->getHookContainer()->run( 'ContentStabilizationResetState' );
		return $output;
	}

	protected function getState(): string {
		return $this->getView()->getStatus();
	}

	protected function getView(): ?StableView {
		$this->getServiceContainer()->getHookContainer()->run( 'ContentStabilizationResetState' );
		$view = $this->lookup->getStableView( $this->pageToTest, $this->testUser, [ 'forceUnstable' => true ] );
		$this->assertNotNull( $view, 'No stable view available' );
		return $view;
	}

	protected function describeView(): string {
		return json_encode(
			$this->getView()->jsonSerialize(),
						   JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_PRETTY_PRINT
		);
	}

	/**
	 * Page was never approved: the script must approve it (addStablePoint path)
	 */
	public function testNeverApprovedPageIsApproved() {
		$this->assertNull( $this->lookup->getLastStablePoint( $this->pageToTest ) );

		$output = $this->runScript( [ $this->pageToTest->getPrefixedText() ] );

		$this->assertStringContainsString( 'Stabilized 1 pages, failed to stabilize 0 pages', $output );
		$this->assertNotNull( $this->lookup->getLastStablePoint( $this->pageToTest ) );
		$this->assertSame( StableView::STATE_STABLE, $this->getState() );
	}

	/**
	 * Ticket #51237: page is already approved, but a resource changed afterwards.
	 * The script must renew the approval instead of failing.
	 */
	public function testApprovedPageWithChangedResourceIsRenewed() {
		$this->approvePage();
		$this->changeResource();
		$this->assertSame(
			$this->getStateAfterResourceChange(),
						  $this->getState(),
						  'State before running the script: ' . $this->describeView()
		);

		$output = $this->runScript( [ $this->pageToTest->getPrefixedText() ] );

		$expected = $this->getStateAfterResourceChange() === StableView::STATE_STABLE
			? 'Stabilized 0 pages, failed to stabilize 0 pages, skipped 1 pages'
			: 'Stabilized 1 pages, failed to stabilize 0 pages';
		$this->assertStringContainsString( $expected, $output );
		$this->assertSame( StableView::STATE_STABLE, $this->getState(), 'State after running the script' );
	}

	/**
	 * Page is approved and nothing changed: it is skipped, not counted as a failure
	 */
	public function testUpToDateApprovedPageIsSkipped() {
		$this->approvePage();

		$output = $this->runScript( [ $this->pageToTest->getPrefixedText() ] );

		$this->assertStringContainsString(
			'Stabilized 0 pages, failed to stabilize 0 pages, skipped 1 pages',
			$output
		);
		$this->assertSame( StableView::STATE_STABLE, $this->getState() );
	}

	/**
	 * Nonexistent page: counts as failure and (without --verbose) the script says how to see why
	 */
	public function testMissingPageShowsVerboseHint() {
		$output = $this->runScript( [ 'Page that does not exist 12345' ] );

		$this->assertStringContainsString( 'Stabilized 0 pages, failed to stabilize 1 pages', $output );
		$this->assertStringContainsString( 'Run with --verbose', $output );
	}
}
