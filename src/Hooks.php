<?php
declare( strict_types = 1 );

namespace MediaWiki\Extensions\Nimiarkisto;

use MediaWiki\Cache\Hook\MessageCacheFetchOverridesHook;
use MediaWiki\Hook\BeforePageDisplayHook;
use MediaWiki\Hook\ParserFirstCallInitHook;
use MediaWiki\Html\Html;
use MediaWiki\Parser\Sanitizer;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Preferences\Hook\GetPreferencesHook;
use MediaWiki\SpecialPage\SpecialPage;
use Override;
use RuntimeException;
use Wikibase\Client\WikibaseClient;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\NumericPropertyId;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\DataModel\Statement\Statement;

/**
 * @author Niklas Laxström
 * @license GPL-2.0-or-later
 */
class Hooks implements
	BeforePageDisplayHook,
	MessageCacheFetchOverridesHook,
	ParserFirstCallInitHook,
	GetPreferencesHook
{
	public function __construct(
		private readonly PermissionManager $permissionManager
	) {
	}

	/**
	 * Add Nimiarkisto modules and branding before displaying a page.
	 *
	 * @param \MediaWiki\Output\OutputPage $out
	 * @param mixed $skin Skin object; the class namespace depends on the MediaWiki version
	 */
	#[Override]
	public function onBeforePageDisplay( $out, $skin ): void {
		$user = $out->getUser();

		$out->addModuleStyles( [ 'nimiarkisto', 'nimiarkistokartta.styles' ] );
		$out->addModules( 'nimiarkistokartta.init' );

		if ( !$this->permissionManager->userHasRight( $user, 'alledit' ) ) {
			$out->addBodyClasses( 'na-user--limited' );
		}

		if ( $user->isAnon() ) {
			$out->addBodyClasses( 'na-user--anon' );
		}

		$overrides = [
			'sv' => 'sv',
			'sms' => 'sms',
			'smn' => 'smn',
			'se' => 'se',
		];

		$userLang = $out->getLanguage()->getCode();
		$lang = $overrides[ $userLang ] ?? 'fi';

		global $wgTimelessWordmark, $wgTimelessLogo;
		$wgTimelessWordmark = [
			'1x' => "/logo-$lang.svg",
			'width' => null,
			'height' => 35,
		];

		$wgTimelessLogo = [
			'1x' => "/logo-$lang.svg",
			'width' => 160,
			'height' => null,
		];
	}

	/**
	 * Register Nimiarkisto parser functions.
	 *
	 * @param \MediaWiki\Parser\Parser $parser
	 */
	#[Override]
	public function onParserFirstCallInit( $parser ): void {
		$parser->setFunctionHook( 'nac', static function ( $parser, $param1 = '' ): array {
			$output = Sanitizer::decodeCharReferences( $param1 );
			$output = str_replace( [ "'", '"' ], [ '′', '″' ], $output );
			return [ $output ];
		} );

		// Use JavaScript to move the title in the DOM
		$parser->setFunctionHook( 'mytitle', static function (): array {
			$output = <<<HTML
<div id="mytitleplaceholder"></div>
<script>
document.getElementById( 'mytitleplaceholder' )
	.appendChild( document.getElementById( 'firstHeading' ) );
</script>
HTML;
			return [ $output, 'noparse' => true, 'isHTML' => true ];
		} );

		$parser->setFunctionHook( 'nimilippukuvat', function ( $parser, string $param1 = '' ): array {
			$out = '';

			try {
				$images = $this->getImages( $param1 );
				$sp = SpecialPage::getTitleFor( 'FSIS' );
				foreach ( $images as $x ) {
					$out .= Html::element(
						'img',
						[ 'src' => $sp->getLocalUrl( [ 'g' => $x[ 'group' ], 'f' => $x[ 'file' ] ] ) ]
					);
				}
			} catch ( RuntimeException $runtimeException ) {
				$out = htmlspecialchars( "ERROR: {$runtimeException->getMessage()}" );
			}

			return [ $out, 'isHTML' => true ];
		} );
	}

	private function getImages( string $input ): array {
		$entityLookup = WikibaseClient::getStore()->getEntityLookup();

		// kl = keruulippu, nl = nimilippu
		$klEntityId = WikibaseClient::getEntityIdParser()->parse( $input );
		$klEntity = $entityLookup->getEntity( $klEntityId );
		if ( !$klEntity instanceof Item ) {
			return [];
		}

		$P10037 = new NumericPropertyId( 'P10037' );
		$producerStatements = $klEntity->getStatements()->getByPropertyId( $P10037 )->toArray();
		if ( $producerStatements === [] ) {
			return [];
		}

		$group = match ( $this->getPropertyValueQid( $producerStatements[0] ) ) {
			'Q23' => 'Kotus',
			'Q33' => 'SLS',
			default => null,
		};
		if ( $group === null ) {
			return [];
		}

		$P10025 = new NumericPropertyId( 'P10025' );
		$nameTypeStatements = $klEntity->getStatements()->getByPropertyId( $P10025 )->toArray();
		if ( $nameTypeStatements === [] ) {
			return [];
		}

		// Q11 is "person name"
		if ( $this->getPropertyValueQid( $nameTypeStatements[0] ) === 'Q11' ) {
			return [];
		}

		$P10014 = new NumericPropertyId( 'P10014' );
		$collectionStatements = $klEntity->getStatements()->getByPropertyId( $P10014 )->toArray();
		if ( $collectionStatements === [] ) {
			return [];
		}

		$collection = $this->getPropertyValueQid( $collectionStatements[0] );

		$images = [];

		$P10029 = new NumericPropertyId( 'P10029' );
		$klStatements = $klEntity->getStatements()->getByPropertyId( $P10029 );
		foreach ( $klStatements as $klStatement ) {
			$klSnak = $klStatement->getMainSnak();
			if ( !$klSnak instanceof PropertyValueSnak ) {
				continue;
			}

			$klValue = $klSnak->getDataValue();
			if ( !$klValue instanceof EntityIdValue ) {
				continue;
			}

			$nlEntityId = $klValue->getEntityId();

			$nlEntity = $entityLookup->getEntity( $nlEntityId );
			if ( !$nlEntity instanceof Item ) {
				continue;
			}

			// Whether image is hidden or not
			$P10041 = new NumericPropertyId( 'P10041' );
			$jsStatements = $nlEntity->getStatements()->getByPropertyId( $P10041 );
			foreach ( $jsStatements as $jsStatement ) {
				if ( $this->getPropertyValueQid( $jsStatement ) === 'Q28' ) {
					continue 2;
				}
			}

			$P10020 = new NumericPropertyId( 'P10020' );
			$nlStatements = $nlEntity->getStatements()->getByPropertyId( $P10020 );
			foreach ( $nlStatements as $nlStatement ) {
				$nlSnak = $nlStatement->getMainSnak();
				if ( !$nlSnak instanceof PropertyValueSnak ) {
					continue;
				}

				$name = $nlSnak->getDataValue()->getValue();
				if ( $group === 'Kotus' && $collection === 'Q34' ) {
					// 1-kokoelma
					$name = mb_strtoupper( $name );
					$name = str_replace( 'KOTUS-', 'kotus-', $name );
					$name = str_replace( '.JPG', '.jpg', $name );
				}

				$images[] = [
					'group' => $group,
					'file' => $name,
				];
			}
		}

		return $images;
	}

	private function getPropertyValueQid( Statement $statement ): ?string {
		$snak = $statement->getMainSnak();
		if ( !$snak instanceof PropertyValueSnak ) {
			return null;
		}

		$value = $snak->getDataValue();
		if ( $value instanceof EntityIdValue ) {
			return $value->getEntityId()->getSerialization();
		}

		return null;
	}

	/**
	 * Provide Nimiarkisto message overrides.
	 *
	 * @param array<string, mixed> &$overrides
	 */
	#[Override]
	public function onMessageCacheFetchOverrides( array &$overrides ): void {
		static $locals = null;
		$locals ??= (array)json_decode( file_get_contents( __DIR__ . '/../i18n/en.json' ), true );

		foreach ( array_keys( $locals ) as $key ) {
			if ( str_starts_with( $key, 'nimiarkisto-override-' ) ) {
				$original = substr( $key, strlen( 'nimiarkisto-override-' ) );
				$overrides[$original] = $key;
			}
		}
	}

	/**
	 * Add a link to the account-vanishing request page to user preferences.
	 *
	 * @param \MediaWiki\User\User $user
	 * @param array<string, mixed> &$preferences
	 */
	#[Override]
	public function onGetPreferences( $user, &$preferences ): void {
		$preferences['requestvanish-link'] = [
			'type' => 'info',
			'raw' => true,
			'default' => Html::element(
				'a',
				[ 'href' => SpecialPage::getTitleFor( 'RequestVanish' )->getLocalURL() ],
				wfMessage( 'requestvanish-preferences-link' )->text()
			),
			'label-message' => 'requestvanish-preferences-label',
			'section' => 'personal/info',
		];
	}
}
