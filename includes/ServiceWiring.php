<?php

declare( strict_types=1 );

use MediaWiki\Config\ServiceOptions;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\Hooks\HookRunner;
use MediaWiki\Extension\WikimediaAntiAbuse\Notifications\EchoPersonalInfoFlagNotificationDeleter;
use MediaWiki\Extension\WikimediaAntiAbuse\Notifications\NullPersonalInfoFlagNotificationDeleter;
use MediaWiki\Extension\WikimediaAntiAbuse\Notifications\PersonalInfoFlagNotifier;
use MediaWiki\Extension\WikimediaAntiAbuse\Notifications\PersonalInfoFlagUserLocator;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountBlockLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseManager;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewCaseUserLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewEnabledTagsProvider;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewInstrumentationClient;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewQueueLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewTagService;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewVerdictAttribution;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewVerdictAttributionFormatter;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewVerdictBylineLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewVerdictPerformerLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewVerdictRequestLogger;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\ContentPolicyEvaluator;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\ContentPolicyScoreEventLogger;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\CrossWikiJobPusher;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\FlaggedEditCounter;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\IAbuseReviewInstrumentationClient;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\IContentPolicyScoreEventLogger;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\NoOpAbuseReviewInstrumentationClient;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\NoOpContentPolicyScoreEventLogger;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\RevisionSnippetGenerator;
use MediaWiki\Extension\WikimediaAntiAbuse\Special\FlaggedAccountsTab;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\WikiMap\WikiMap;

// PHP unit does not understand code coverage for this file
// as the @covers annotation cannot cover a specific file
// This is fully tested in ServiceWiringTest.php
// @codeCoverageIgnoreStart

/** @phpcs-require-sorted-array */
return [
	'WikimediaAntiAbuseAbuseReviewAccountBlockLookup' => static function (
		MediaWikiServices $services
	): AbuseReviewAccountBlockLookup {
		$globalBlockLookup = null;
		if ( $services->getExtensionRegistry()->isLoaded( 'GlobalBlocking' ) ) {
			$globalBlockLookup = $services->getService( 'GlobalBlocking.GlobalBlockLookup' );
		}
		$globalUserSelectQueryBuilderFactory = null;
		if ( $services->getExtensionRegistry()->isLoaded( 'CentralAuth' ) ) {
			$globalUserSelectQueryBuilderFactory = $services->getService(
				'CentralAuth.GlobalUserSelectQueryBuilderFactory'
			);
		}

		return new AbuseReviewAccountBlockLookup(
			$services->getDatabaseBlockStore(),
			$services->getCentralIdLookup(),
			$globalBlockLookup,
			$globalUserSelectQueryBuilderFactory
		);
	},

	'WikimediaAntiAbuseAbuseReviewAccountCaseLookup' => static fn (
		MediaWikiServices $services
	) => new AbuseReviewAccountCaseLookup(
		$services->getConnectionProvider(),
		$services->getActorNormalization()
	),

	'WikimediaAntiAbuseAbuseReviewAccountCaseManager' => static fn (
		MediaWikiServices $services
	) => new AbuseReviewAccountCaseManager(
		$services->getConnectionProvider(),
		$services->getActorNormalization()
	),

	'WikimediaAntiAbuseAbuseReviewCaseUserLookup' => static fn (
		MediaWikiServices $services
	) => new AbuseReviewCaseUserLookup(
		array_values( array_filter(
			AbuseReviewAccountQueue::cases(),
			static fn ( AbuseReviewAccountQueue $queue ): bool =>
				(bool)$services->getMainConfig()->get( $queue->getEnableConfigName() )
		) ),
		$services->getUserIdentityLookup(),
		$services->getActorNormalization(),
		$services->get( 'WikimediaAntiAbuseAbuseReviewAccountBlockLookup' ),
		$services->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseLookup' ),
		$services->get( 'WikimediaAntiAbuseAbuseReviewEnabledTagsProvider' )
	),

	'WikimediaAntiAbuseAbuseReviewEnabledTagsProvider' => static fn (
		MediaWikiServices $services
	) => new AbuseReviewEnabledTagsProvider(
		new ServiceOptions(
			AbuseReviewEnabledTagsProvider::CONSTRUCTOR_OPTIONS,
			$services->getMainConfig()
		),
		$services->getChangeTagsStore()
	),

	'WikimediaAntiAbuseAbuseReviewInstrumentationClient' => static function (
		MediaWikiServices $services
	): IAbuseReviewInstrumentationClient {
		// If EventLogging is not installed, return the no-op client so callers can call it safely.
		if ( !$services->has( 'EventLogging.MetricsClientFactory' ) ) {
			return new NoOpAbuseReviewInstrumentationClient();
		}

		return new AbuseReviewInstrumentationClient( $services->getService( 'EventLogging.MetricsClientFactory' ) );
	},

	'WikimediaAntiAbuseAbuseReviewQueueLookup' => static fn (
		MediaWikiServices $services
	) => new AbuseReviewQueueLookup(
		new ServiceOptions( AbuseReviewQueueLookup::CONSTRUCTOR_OPTIONS, $services->getMainConfig() ),
		$services->getConnectionProvider(),
		$services->getRevisionStore(),
		$services->getChangeTagsStore()
	),

	'WikimediaAntiAbuseAbuseReviewTagService' => static function ( MediaWikiServices $services ) {
		return new AbuseReviewTagService(
			$services->get( 'WikimediaAntiAbuseAbuseReviewEnabledTagsProvider' ),
			$services->getChangeTagsStore(),
			$services->getActorNormalization(),
			$services->get( 'WikimediaAntiAbuseAbuseReviewVerdictAttribution' ),
			$services->getConnectionProvider(),
			$services->getRevisionLookup(),
			$services->getArchivedRevisionLookup(),
			$services->getReadOnlyMode(),
			$services->get( 'WikimediaAntiAbusePersonalInfoFlagNotificationDeleter' ),
			$services->get( 'WikimediaAntiAbuseLogger' )
		);
	},

	'WikimediaAntiAbuseAbuseReviewVerdictAttribution' => static fn (
		MediaWikiServices $services
	) => new AbuseReviewVerdictAttribution( $services->get( 'WikimediaAntiAbuseLogger' ) ),

	'WikimediaAntiAbuseAbuseReviewVerdictAttributionFormatter' => static fn (
		MediaWikiServices $services
	) => new AbuseReviewVerdictAttributionFormatter(
		$services->getLinkRenderer(),
		$services->getTitleFactory()
	),

	'WikimediaAntiAbuseAbuseReviewVerdictBylineLookup' => static fn (
		MediaWikiServices $services
	) => new AbuseReviewVerdictBylineLookup(
		$services->get( 'WikimediaAntiAbuseAbuseReviewVerdictPerformerLookup' ),
		$services->get( 'WikimediaAntiAbuseAbuseReviewVerdictAttributionFormatter' ),
		$services->getLinkBatchFactory()
	),

	'WikimediaAntiAbuseAbuseReviewVerdictPerformerLookup' => static fn (
		MediaWikiServices $services
	) => new AbuseReviewVerdictPerformerLookup(
		$services->getChangeTagsStore(),
		$services->getUserIdentityLookup(),
		$services->get( 'WikimediaAntiAbuseAbuseReviewVerdictAttribution' ),
		$services->getConnectionProvider(),
		$services->get( 'WikimediaAntiAbuseAbuseReviewEnabledTagsProvider' )
	),

	'WikimediaAntiAbuseAbuseReviewVerdictRequestLogger' => static fn (
		MediaWikiServices $services
	) => new AbuseReviewVerdictRequestLogger( $services->get( 'WikimediaAntiAbuseLogger' ) ),

	'WikimediaAntiAbuseContentPolicyEvaluator' => static fn (
		MediaWikiServices $services
	) => new ContentPolicyEvaluator(
		new ServiceOptions(
			ContentPolicyEvaluator::CONSTRUCTOR_OPTIONS,
			$services->getMainConfig()
		),
		$services->getHttpRequestFactory(),
		$services->getFormatterFactory(),
		$services->getStatsFactory(),
		LoggerFactory::getInstance( 'WikimediaAntiAbuse' )
	),

	'WikimediaAntiAbuseContentPolicyScoreEventLogger' => static function (
		MediaWikiServices $services
	): IContentPolicyScoreEventLogger {
		// If EventLogging or EventBus is not installed, return the no-op logger so callers can call it safely.
		if ( !$services->has( 'EventLogging.EventSubmitter' ) || !$services->has( 'EventBus.UserEntitySerializer' ) ) {
			return new NoOpContentPolicyScoreEventLogger();
		}

		return new ContentPolicyScoreEventLogger(
			$services->getService( 'EventLogging.EventSubmitter' ),
			$services->getService( 'EventBus.UserEntitySerializer' )
		);
	},

	'WikimediaAntiAbuseCrossWikiJobPusher' => static fn ( MediaWikiServices $services ) => new CrossWikiJobPusher(
		$services->getJobQueueGroupFactory(),
		$services->get( 'WikimediaAntiAbuseLogger' ),
		$services->getExtensionRegistry()->isLoaded( 'CentralAuth' ),
		WikiMap::getCurrentWikiId()
	),

	'WikimediaAntiAbuseFlaggedAccountsTab' => static fn ( MediaWikiServices $services ) => new FlaggedAccountsTab(
		$services->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseLookup' ),
		$services->get( 'WikimediaAntiAbuseAbuseReviewCaseUserLookup' ),
		$services->get( 'WikimediaAntiAbuseAbuseReviewEnabledTagsProvider' ),
		$services->get( 'WikimediaAntiAbuseAbuseReviewVerdictPerformerLookup' ),
		$services->get( 'WikimediaAntiAbuseAbuseReviewVerdictAttributionFormatter' ),
		$services->getConnectionProvider(),
		$services->getLinkBatchFactory(),
		$services->get( 'WikimediaAntiAbuseLogger' )
	),

	'WikimediaAntiAbuseFlaggedEditCounter' => static fn (
		MediaWikiServices $services
	) => new FlaggedEditCounter(
		$services->getConnectionProvider(),
		$services->getChangeTagsStore(),
		$services->getUserIdentityLookup()
	),

	'WikimediaAntiAbuseHookRunner' => static fn (
		MediaWikiServices $services
	) => new HookRunner( $services->getHookContainer() ),

	'WikimediaAntiAbuseLogger' => static fn () => LoggerFactory::getInstance( 'WikimediaAntiAbuse' ),

	'WikimediaAntiAbusePersonalInfoFlagNotificationDeleter' => static function (
		MediaWikiServices $services
	) {
		$enabled = $services->getMainConfig()->get( 'WikimediaAntiAbuseEnablePersonalInfoFlagNotifications' )
			&& $services->getExtensionRegistry()->isLoaded( 'Echo' );

		if ( !$enabled ) {
			return new NullPersonalInfoFlagNotificationDeleter();
		}

		return new EchoPersonalInfoFlagNotificationDeleter(
			$services->get( 'EchoEventMapper' ),
			$services->get( 'EchoEventController' )
		);
	},

	'WikimediaAntiAbusePersonalInfoFlagNotifier' => static fn (
		MediaWikiServices $services
	) => new PersonalInfoFlagNotifier(
		// Notifications require both the feature flag and Echo; fold the Echo-loaded guard in here
		// so the notifier stays free of any Echo dependency when it is disabled.
		$services->getMainConfig()->get( 'WikimediaAntiAbuseEnablePersonalInfoFlagNotifications' )
			&& ExtensionRegistry::getInstance()->isLoaded( 'Echo' ),
		$services->getNotificationService(),
		$services->getService( 'WikimediaAntiAbusePersonalInfoFlagUserLocator' )
	),

	'WikimediaAntiAbusePersonalInfoFlagUserLocator' => static fn (
		MediaWikiServices $services
	) => new PersonalInfoFlagUserLocator(
		$services->getConnectionProvider(),
		$services->getChangeTagsStore(),
		$services->getUserIdentityLookup(),
		$services->getUserFactory(),
		$services->getService( 'WikimediaAntiAbuseLogger' ),
		$services->getUserOptionsLookup(),
		$services->getCentralIdLookup(),
		// If GlobalPreferences is not installed, global opt-ins do not exist.
		$services->has( 'GlobalPreferences.GlobalPreferencesConnectionProvider' )
			? $services->getService( 'GlobalPreferences.GlobalPreferencesConnectionProvider' )
			: null
	),

	'WikimediaAntiAbuseRevisionSnippetGenerator' => static fn (
		MediaWikiServices $services
	) => new RevisionSnippetGenerator(
		$services->getRevisionLookup(),
		$services->getArchivedRevisionLookup(),
		$services->getTitleFormatter()
	),
];
// @codeCoverageIgnoreEnd
