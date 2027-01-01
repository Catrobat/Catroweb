<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Moderation;

use App\Moderation\TextSanitizer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[CoversClass(TextSanitizer::class)]
#[Group('unit')]
class TextSanitizerTest extends TestCase
{
  private TextSanitizer $sanitizer;
  private string $wordListDir;
  private string $allowlistPath;

  #[\Override]
  protected function setUp(): void
  {
    $this->wordListDir = dirname(__DIR__, 3).'/config/moderation/wordlists';
    $this->allowlistPath = dirname(__DIR__, 3).'/config/moderation/link_allowlist.php';
    $requestStack = $this->createStub(RequestStack::class);
    $this->sanitizer = new TextSanitizer($requestStack, $this->wordListDir);
  }

  private function createSanitizerWithAllowlist(): TextSanitizer
  {
    $requestStack = $this->createStub(RequestStack::class);

    return new TextSanitizer(
      $requestStack,
      $this->wordListDir,
      linkAllowlistEnabled: true,
      linkAllowlistPath: $this->allowlistPath
    );
  }

  // --- Null / Empty / Normal ---

  public function testSanitizeReturnsNullForNull(): void
  {
    $this->assertNull($this->sanitizer->sanitizeWithLocale(null));
  }

  public function testSanitizeReturnsEmptyForEmpty(): void
  {
    $this->assertSame('', $this->sanitizer->sanitizeWithLocale(''));
  }

  public function testSanitizePreservesNormalText(): void
  {
    $this->assertSame('Hello, world!', $this->sanitizer->sanitizeWithLocale('Hello, world!'));
  }

  // --- Invisible character removal ---

  #[DataProvider('invisibleCharacterProvider')]
  public function testStripsInvisibleCharacters(string $input, string $expected): void
  {
    $this->assertSame($expected, $this->sanitizer->sanitizeWithLocale($input));
  }

  /**
   * @return array<string, array{string, string}>
   */
  public static function invisibleCharacterProvider(): array
  {
    return [
      'zero-width space' => ["hel\u{200B}lo", 'hello'],
      'zero-width non-joiner' => ["hel\u{200C}lo", 'hello'],
      'zero-width joiner' => ["hel\u{200D}lo", 'hello'],
      'soft hyphen' => ["hel\u{00AD}lo", 'hello'],
      'word joiner' => ["hel\u{2060}lo", 'hello'],
      'BOM' => ["\u{FEFF}hello", 'hello'],
      'LTR mark' => ["he\u{200E}llo", 'hello'],
      'RTL mark' => ["he\u{200F}llo", 'hello'],
      'multiple types' => ["\u{FEFF}h\u{200B}e\u{200C}l\u{200D}l\u{00AD}o\u{2060}", 'hello'],
    ];
  }

  // --- Email redaction ---

  public function testRedactsSimpleEmail(): void
  {
    $this->assertSame(
      'Contact me at [contact removed] for info',
      $this->sanitizer->sanitizeWithLocale('Contact me at user@example.com for info')
    );
  }

  public function testRedactsEmailWithSubdomain(): void
  {
    $this->assertSame(
      'Send to [contact removed]',
      $this->sanitizer->sanitizeWithLocale('Send to user@mail.example.co.uk')
    );
  }

  public function testRedactsMultipleEmails(): void
  {
    $this->assertSame(
      '[contact removed] and [contact removed]',
      $this->sanitizer->sanitizeWithLocale('a@b.com and c@d.org')
    );
  }

  // --- Phone number redaction ---

  public function testRedactsInternationalPhoneWithPlus(): void
  {
    $this->assertSame(
      'Call [contact removed] now',
      $this->sanitizer->sanitizeWithLocale('Call +1 234 567 8900 now')
    );
  }

  public function testRedactsInternationalPhoneWith00(): void
  {
    $this->assertSame(
      'Call [contact removed] now',
      $this->sanitizer->sanitizeWithLocale('Call 0044 7911 123456 now')
    );
  }

  public function testRedactsPhoneWithDashes(): void
  {
    $this->assertSame(
      'Call [contact removed]',
      $this->sanitizer->sanitizeWithLocale('Call +49-170-1234567')
    );
  }

  public function testDoesNotRedactShortNumbers(): void
  {
    $this->assertSame(
      'Code is +12345',
      $this->sanitizer->sanitizeWithLocale('Code is +12345')
    );
  }

  // --- Contact link redaction ---

  #[DataProvider('contactLinkProvider')]
  public function testRedactsContactLinks(string $input, string $expected): void
  {
    $this->assertSame($expected, $this->sanitizer->sanitizeWithLocale($input));
  }

  /**
   * @return array<string, array{string, string}>
   */
  public static function contactLinkProvider(): array
  {
    return [
      'discord.gg' => ['Join https://discord.gg/abc123 now', 'Join [contact removed] now'],
      'discord.com/invite' => ['Join https://discord.com/invite/abc now', 'Join [contact removed] now'],
      'telegram' => ['Chat at https://t.me/mygroup', 'Chat at [contact removed]'],
      'whatsapp chat' => ['https://chat.whatsapp.com/invite123', '[contact removed]'],
      'wa.me' => ['https://wa.me/1234567890', '[contact removed]'],
      'snapchat' => ['Add me https://snapchat.com/add/myuser', 'Add me [contact removed]'],
      'instagram' => ['Follow https://instagram.com/myuser', 'Follow [contact removed]'],
      'instagr.am' => ['https://instagr.am/myuser', '[contact removed]'],
      'kik' => ['https://kik.me/myuser', '[contact removed]'],
      'tiktok profile' => ['https://tiktok.com/@myuser', '[contact removed]'],
      'tiktok short' => ['https://vm.tiktok.com/abc123', '[contact removed]'],
      'facebook' => ['https://facebook.com/myuser', '[contact removed]'],
      'fb.me' => ['https://fb.me/myuser', '[contact removed]'],
      'messenger' => ['https://m.me/myuser', '[contact removed]'],
      'signal' => ['https://signal.me/#p/abc', '[contact removed]'],
      'skype' => ['https://join.skype.com/abc123', '[contact removed]'],
      'twitter' => ['https://twitter.com/myuser', '[contact removed]'],
      'x.com' => ['https://x.com/myuser', '[contact removed]'],
      'twitch' => ['https://twitch.tv/myuser', '[contact removed]'],
    ];
  }

  #[DataProvider('messengerHandleProvider')]
  public function testRedactsMessengerHandles(string $input, string $expected): void
  {
    $this->assertSame($expected, $this->sanitizer->sanitizeWithLocale($input));
  }

  /**
   * @return array<string, array{string, string}>
   */
  public static function messengerHandleProvider(): array
  {
    return [
      'russian telegram channels' => ['ТГК: @Some_Chan @OtherOne', 'ТГК: [contact removed]'],
      'tg' => ['my tg @someuser', 'my tg [contact removed]'],
      'telegram' => ['Telegram - @someuser, @second', 'Telegram - [contact removed]'],
      'discord' => ['add me on discord @coolkid', 'add me on discord [contact removed]'],
      'snapchat' => ['SNAPCHAT: @cool.kid', 'SNAPCHAT: [contact removed]'],
      'german spelling' => ['telegramm @someuser', 'telegramm [contact removed]'],
      'is' => ['my telegram is @someuser', 'my telegram is [contact removed]'],
      'arrow' => ['tg -> @someuser', 'tg -> [contact removed]'],
      'snap the coding language stays' => ['I made this in Snap @lena thanks', 'I made this in Snap @lena thanks'],
      'signal as game word stays' => ['when I receive signal @player1', 'when I receive signal @player1'],
      'mention stays' => ['thanks @coolkid for the art', 'thanks @coolkid for the art'],
      'messenger without handle stays' => ['my most used app is Discord', 'my most used app is Discord'],
      'word containing tg stays' => ['bigtg @coolkid', 'bigtg @coolkid'],
    ];
  }

  // --- URI scheme redaction ---

  #[DataProvider('uriSchemeProvider')]
  public function testRedactsUriSchemes(string $input, string $expected): void
  {
    $this->assertSame($expected, $this->sanitizer->sanitizeWithLocale($input));
  }

  /**
   * @return array<string, array{string, string}>
   */
  public static function uriSchemeProvider(): array
  {
    return [
      'skype' => ['skype://user?chat', '[contact removed]'],
      'telegram' => ['tg://resolve?domain=user', '[contact removed]'],
      'whatsapp' => ['whatsapp://send?phone=123', '[contact removed]'],
      'viber' => ['viber://chat?number=123', '[contact removed]'],
      'line' => ['line://ti/p/user', '[contact removed]'],
    ];
  }

  // --- Profanity filtering ---

  public function testFiltersProfanityWord(): void
  {
    $this->assertSame('What the **** is this', $this->sanitizer->sanitizeWithLocale('What the fuck is this'));
  }

  public function testFiltersProfanityCaseInsensitive(): void
  {
    $this->assertSame('What the **** is this', $this->sanitizer->sanitizeWithLocale('What the FUCK is this'));
  }

  public function testDoesNotFilterPartialWordClassic(): void
  {
    $this->assertSame('This is a classic game', $this->sanitizer->sanitizeWithLocale('This is a classic game'));
  }

  public function testDoesNotFilterPartialWordScunthorpe(): void
  {
    $this->assertSame('I live in Scunthorpe', $this->sanitizer->sanitizeWithLocale('I live in Scunthorpe'));
  }

  public function testDoesNotFilterPartialWordAssassinate(): void
  {
    $this->assertSame('assassinate the target', $this->sanitizer->sanitizeWithLocale('assassinate the target'));
  }

  public function testDoesNotFilterPartialWordGrass(): void
  {
    $this->assertSame('The grass is green', $this->sanitizer->sanitizeWithLocale('The grass is green'));
  }

  public function testFiltersMultipleProfanityWords(): void
  {
    $this->assertSame('This **** is **** annoying', $this->sanitizer->sanitizeWithLocale('This shit is damn annoying'));
  }

  public function testProfanityReplacementMatchesLength(): void
  {
    $this->assertSame('What an ***', $this->sanitizer->sanitizeWithLocale('What an ass'));
  }

  // --- Leetspeak detection ---

  public function testDetectsLeetspeak(): void
  {
    $this->assertSame('What the ****', $this->sanitizer->sanitizeWithLocale('What the f4ck'));
  }

  public function testDetectsLeetspeakDollarSign(): void
  {
    $this->assertSame('You are an *******', $this->sanitizer->sanitizeWithLocale('You are an a$$hole'));
  }

  public function testDetectsLeetspeakComplex(): void
  {
    $this->assertSame('What a **** show', $this->sanitizer->sanitizeWithLocale('What a $h1t show'));
  }

  #[DataProvider('plainNumberProvider')]
  public function testKeepsPlainNumbers(string $text): void
  {
    $this->assertSame($text, $this->sanitizer->sanitizeWithLocale($text));
  }

  /**
   * @return array<string, array{string}>
   */
  public static function plainNumberProvider(): array
  {
    return [
      'a number alone' => ['455'],
      'score' => ['My highscore is 455'],
      'level' => ['I reached level 717'],
      'code' => ['The code is 8008'],
      'room' => ['Room 7175'],
      'points with a plus sign' => ['You get +17 coins'],
    ];
  }

  public function testDetectsLeetspeakMadeMostlyOfDigits(): void
  {
    $this->assertSame('*** *** **** 455', $this->sanitizer->sanitizeWithLocale('a55 @55 b00b 455'));
  }

  // --- Homoglyph detection ---

  public function testDetectsCyrillicHomoglyphs(): void
  {
    // "ass" with Cyrillic а (U+0430) instead of Latin a
    $this->assertSame('***', $this->sanitizer->sanitizeWithLocale("\u{0430}ss"));
  }

  // --- Spaced characters ---

  public function testDetectsSpacedCharacters(): void
  {
    $this->assertSame('******* this', $this->sanitizer->sanitizeWithLocale('f u c k this'));
  }

  public function testDetectsSpacedCharactersMultipleSpaces(): void
  {
    $this->assertSame('********** this', $this->sanitizer->sanitizeWithLocale('f  u  c  k this'));
  }

  // --- Unicode word boundaries (synthetic neutral fixture) ---

  #[DataProvider('unicodeWordBoundaryProvider')]
  public function testUnicodeWordBoundaries(string $input, string $expected): void
  {
    $words = [
      'sample',
      'café',
      'über',
      'привет',
      'привіт',
      'κόσμος',
      'مرحبا',
      'नमस्ते',
      "\u{0915}\u{0916}\u{0917}",
      "\u{0995}\u{0996}\u{09BE}",
      "\u{0A97}\u{0A98}\u{0ABE}",
      "\u{0C95}\u{0C96}\u{0CBE}",
      "\u{0E01}\u{0E32}\u{0E49}",
      'テスト',
      '测试',
      '테스트',
      'onlystar*',
      'suffix.',
      '@prefix',
    ];

    $dir = sys_get_temp_dir().'/catroweb_text_sanitizer_'.bin2hex(random_bytes(8));
    if (!mkdir($dir, 0o700) && !is_dir($dir)) {
      $this->fail('Could not create temporary wordlist directory.');
    }

    $wordListFile = $dir.'/en.txt';
    try {
      if (false === file_put_contents($wordListFile, implode("\n", $words))) {
        $this->fail('Could not write synthetic wordlist file.');
      }

      $sanitizer = new TextSanitizer($this->createStub(RequestStack::class), $dir);
      $this->assertSame($expected, $sanitizer->sanitizeWithLocale($input, 'en'));
    } finally {
      if (is_file($wordListFile)) {
        unlink($wordListFile);
      }
      if (is_dir($dir)) {
        rmdir($dir);
      }
    }
  }

  /**
   * @return array<string, array{string, string}>
   */
  public static function unicodeWordBoundaryProvider(): array
  {
    return [
      'ascii standalone' => ['sample', '******'],
      'ordinary punctuation exclamation' => ['Sample!', '******!'],
      'ordinary punctuation parentheses' => ['(sample)', '(******)'],
      'ordinary punctuation comma' => ['sample,', '******,'],
      'hyphenated token' => ['sample-game', '******-game'],
      'ascii suffix stays intact' => ['samples', 'samples'],
      'ascii prefix stays intact' => ['resample', 'resample'],
      'underscore connector stays intact' => ['sample_1', 'sample_1'],
      'unicode connector stays intact' => ["sample\u{203F}1", "sample\u{203F}1"],
      'trailing non-ascii letter stays intact' => ["sample\u{00E9}", "sample\u{00E9}"],
      'leading non-ascii letter stays intact' => ["\u{00E9}sample", "\u{00E9}sample"],
      'trailing non-spacing mark stays intact' => ["sample\u{0301}", "sample\u{0301}"],
      'trailing devanagari spacing mark stays intact' => ["sample\u{093E}", "sample\u{093E}"],
      'trailing bengali spacing mark stays intact' => ["sample\u{09BE}", "sample\u{09BE}"],
      'trailing enclosing mark stays intact' => ["sample\u{20DD}", "sample\u{20DD}"],
      'accented latin standalone' => ['café', '****'],
      'accented latin uppercase' => ['CAFÉ', '****'],
      'accented latin inside word stays intact' => ['caféine', 'caféine'],
      'german umlaut standalone' => ['über', '****'],
      'russian cyrillic standalone' => ['привет', '******'],
      'russian cyrillic inflected stays intact' => ['привета', 'привета'],
      'ukrainian cyrillic standalone' => ['привіт', '******'],
      'greek standalone' => ['κόσμος', '******'],
      'arabic standalone' => ['مرحبا', '*****'],
      'devanagari standalone' => ['नमस्ते', '******'],
      'devanagari followed by spacing mark stays intact' => ["नमस्ते\u{093E}", "नमस्ते\u{093E}"],
      'bengali spacing-mark-ending standalone' => ["\u{0995}\u{0996}\u{09BE}", '***'],
      'bengali spacing mark followed by non-spacing mark stays intact' => ["\u{0995}\u{0996}\u{09BE}\u{0981}", "\u{0995}\u{0996}\u{09BE}\u{0981}"],
      'bengali spacing mark followed by letter stays intact' => ["\u{0995}\u{0996}\u{09BE}x", "\u{0995}\u{0996}\u{09BE}x"],
      'gujarati spacing-mark-ending standalone' => ["\u{0A97}\u{0A98}\u{0ABE}", '***'],
      'kannada spacing-mark-ending standalone' => ["\u{0C95}\u{0C96}\u{0CBE}", '***'],
      'thai non-spacing-mark-ending standalone' => ["\u{0E01}\u{0E32}\u{0E49}", '***'],
      'japanese standalone' => ['テスト', '***'],
      'chinese standalone' => ['测试', '**'],
      'korean standalone' => ['테스트', '***'],
      'trailing-wildcard entry is skipped standalone' => ['onlystar*', 'onlystar*'],
      'trailing-wildcard entry is skipped before letter' => ['onlystar*x', 'onlystar*x'],
      'trailing-punctuation entry standalone' => ['suffix.', '*******'],
      'trailing-punctuation entry before letter stays intact' => ['suffix.x', 'suffix.x'],
      'leading-punctuation entry standalone' => ['@prefix', '*******'],
      'leading-punctuation entry after letter stays intact' => ['x@prefix', 'x@prefix'],
      'spaced devanagari standalone' => ["\u{0915} \u{0916} \u{0917}", '*****'],
      'spaced devanagari followed by spacing mark stays intact' => ["\u{0915} \u{0916} \u{0917}\u{093E}", "\u{0915} \u{0916} \u{0917}\u{093E}"],
    ];
  }

  // --- Trailing-wildcard wordlist entries (real en list) ---

  #[DataProvider('realEnglishTrailingWildcardProvider')]
  public function testSkipsTrailingWildcardEntriesWithEnglishWordList(string $input, string $expected): void
  {
    $this->assertSame($expected, $this->sanitizer->sanitizeWithLocale($input, 'en'));
  }

  /**
   * @return array<string, array{string, string}>
   */
  public static function realEnglishTrailingWildcardProvider(): array
  {
    return [
      'markdown italic play' => ['Press *play* to start', 'Press *play* to start'],
      'markdown bold big' => ['**big** news', '**big** news'],
      'trailing star love' => ['I love* it', 'I love* it'],
      'trailing star for' => ['This is for* you', 'This is for* you'],
      'spaced trailing star play' => ['Press p l a y * now', 'Press p l a y * now'],
      'bare profanity still filtered' => ['What the fuck', 'What the ****'],
      'parenthesized profanity preserves punctuation' => ['What the (fuck)', 'What the (****)'],
      'bare slur added from trailing-star entry (dunecoon)' => ['dunecoon', '********'],
      'bare slur added from trailing-star entry (chichiman)' => ['chichiman', '*********'],
    ];
  }

  #[DataProvider('removedHarmlessWordProvider')]
  public function testRemovedHarmlessWordsAreNotFiltered(string $input, string $locale): void
  {
    $this->assertSame($input, $this->sanitizer->sanitizeWithLocale($input, $locale));
  }

  /**
   * @return array<string, array{string, string}>
   */
  public static function removedHarmlessWordProvider(): array
  {
    return [
      'chinese age statement' => ['I am 13.', 'zh'],
      'thai shrimp paste' => ['กะปิ', 'th'],
      'gujarati sister-in-law' => ['સાલી', 'gu'],
      'gujarati mother' => ['માડી', 'gu'],
      'gujarati caps' => ['ટોપા', 'gu'],
      'gujarati donkey' => ['ગધેડો', 'gu'],
      'gujarati dog (masculine)' => ['કુત્તો', 'gu'],
      'gujarati dog (feminine)' => ['કુતરી', 'gu'],
      'gujarati old man' => ['બુઢ્ઢો', 'gu'],
    ];
  }

  // --- Multi-language ---

  public function testFiltersGermanProfanityWithDeLocale(): void
  {
    $this->assertSame('Du bist ein *********', $this->sanitizer->sanitizeWithLocale('Du bist ein Arschloch', 'de_DE'));
  }

  public function testFiltersEnglishProfanityWithNonEnglishLocale(): void
  {
    $this->assertSame('What the ****', $this->sanitizer->sanitizeWithLocale('What the fuck', 'de_DE'));
  }

  public function testMissingLocaleWordListStillFiltersEnglish(): void
  {
    $this->assertSame('What the ****', $this->sanitizer->sanitizeWithLocale('What the fuck', 'af_ZA'));
  }

  // --- Turkish dotted capital I ---

  #[DataProvider('dottedCapitalIProvider')]
  public function testDottedCapitalIDoesNotShiftOrHideProfanity(string $input, string $expected): void
  {
    $this->assertSame($expected, $this->sanitizer->sanitizeWithLocale($input, 'tr_TR'));
  }

  /**
   * @return array<string, array{string, string}>
   */
  public static function dottedCapitalIProvider(): array
  {
    return [
      'in a word before' => ['İyi günler, $hit happens', 'İyi günler, **** happens'],
      'repeated before' => ['İİİİ $hit happens', 'İİİİ **** happens'],
      'inside the word' => ['SHİT happens', '**** happens'],
      'clean text' => ['İstanbul İzmir', 'İstanbul İzmir'],
      'clean text with digits' => ['İzmir 2025', 'İzmir 2025'],
    ];
  }

  // --- Combined scenarios ---

  public function testCombinedEmailAndProfanity(): void
  {
    $this->assertSame('Email me at [contact removed] you ****', $this->sanitizer->sanitizeWithLocale('Email me at bad@evil.com you shit'));
  }

  public function testCombinedInvisibleCharsAndProfanity(): void
  {
    $this->assertSame('****', $this->sanitizer->sanitizeWithLocale("fu\u{200B}ck"));
  }

  public function testCombinedContactLinkAndEmail(): void
  {
    $this->assertSame(
      'Join [contact removed] or email [contact removed]',
      $this->sanitizer->sanitizeWithLocale('Join https://discord.gg/abc or email me@test.com')
    );
  }

  public function testFullCombination(): void
  {
    $input = "Join\u{200B} https://t.me/mygroup or email bad@evil.com you shit";
    $expected = 'Join [contact removed] or email [contact removed] you ****';
    $this->assertSame($expected, $this->sanitizer->sanitizeWithLocale($input));
  }

  // --- Locale resolution from request ---

  public function testSanitizeUsesRequestLocale(): void
  {
    $request = new Request();
    $request->setLocale('de_DE');
    $requestStack = new RequestStack();
    $requestStack->push($request);

    $sanitizer = new TextSanitizer($requestStack, $this->wordListDir);
    $this->assertSame('Du bist ein *********', $sanitizer->sanitize('Du bist ein Arschloch'));
  }

  public function testSanitizeFallsBackToEnglishWithoutRequest(): void
  {
    $requestStack = $this->createStub(RequestStack::class);
    $requestStack->method('getCurrentRequest')->willReturn(null);

    $sanitizer = new TextSanitizer($requestStack, $this->wordListDir);
    $this->assertSame('What the ****', $sanitizer->sanitize('What the fuck'));
  }

  public function testSanitizePassesThroughWhenDisabled(): void
  {
    $requestStack = $this->createStub(RequestStack::class);
    $sanitizer = new TextSanitizer($requestStack, $this->wordListDir, enabled: false);
    $this->assertSame('What the fuck', $sanitizer->sanitizeWithLocale('What the fuck'));
  }

  // --- Allowlist-based link redaction (Issue #7388) ---

  public function testAllowlistedDomainIsKept(): void
  {
    $sanitizer = $this->createSanitizerWithAllowlist();
    $this->assertSame(
      'Check out https://github.com/Catrobat/Catroweb for the code',
      $sanitizer->sanitizeWithLocale('Check out https://github.com/Catrobat/Catroweb for the code')
    );
  }

  public function testAllowlistedSubdomainIsKeptWhenListed(): void
  {
    // scratch.mit.edu and share.catrobat.org are explicitly in the seed list
    $sanitizer = $this->createSanitizerWithAllowlist();
    $this->assertSame(
      'Try https://scratch.mit.edu/projects/1 for details',
      $sanitizer->sanitizeWithLocale('Try https://scratch.mit.edu/projects/1 for details')
    );
    $this->assertSame(
      'Share at https://share.catrobat.org/project/123',
      $sanitizer->sanitizeWithLocale('Share at https://share.catrobat.org/project/123')
    );
  }

  public function testCommonSeedSubdomainsAreAllowed(): void
  {
    // Selected subdomains explicitly included in the curated allowlist
    $sanitizer = $this->createSanitizerWithAllowlist();
    $this->assertSame(
      'https://de.wikipedia.org/wiki/Katze',
      $sanitizer->sanitizeWithLocale('https://de.wikipedia.org/wiki/Katze')
    );
    $this->assertSame(
      'https://fr.wikipedia.org/wiki/PHP',
      $sanitizer->sanitizeWithLocale('https://fr.wikipedia.org/wiki/PHP')
    );
    $this->assertSame(
      'https://ja.m.wikipedia.org/wiki/Scratch',
      $sanitizer->sanitizeWithLocale('https://ja.m.wikipedia.org/wiki/Scratch')
    );
    $this->assertSame(
      'https://commons.wikimedia.org/wiki/File:Example.svg',
      $sanitizer->sanitizeWithLocale('https://commons.wikimedia.org/wiki/File:Example.svg')
    );
    $this->assertSame(
      'https://m.youtube.com/watch?v=123',
      $sanitizer->sanitizeWithLocale('https://m.youtube.com/watch?v=123')
    );
    $this->assertSame(
      'https://developer.catrobat.org/credits',
      $sanitizer->sanitizeWithLocale('https://developer.catrobat.org/credits')
    );
  }

  public function testUnlistedSubdomainIsRedacted(): void
  {
    // Exact host matching: unlisted subdomain is not matched even when parent/other subdomains are listed
    $sanitizer = $this->createSanitizerWithAllowlist();
    $this->assertSame(
      'Read [link removed] for details',
      $sanitizer->sanitizeWithLocale('Read https://xx.wikipedia.org/wiki/PHP for details')
    );
    $this->assertSame(
      'Code [link removed]',
      $sanitizer->sanitizeWithLocale('Code https://gist.github.com/example')
    );
  }

  public function testNormalSentencesNotTreatedAsDomains(): void
  {
    $sanitizer = $this->createSanitizerWithAllowlist();
    $this->assertSame(
      'I finished it. At home',
      $sanitizer->sanitizeWithLocale('I finished it. At home')
    );
    $this->assertSame(
      'Hello. Me too!',
      $sanitizer->sanitizeWithLocale('Hello. Me too!')
    );
    $this->assertSame(
      'Done. It works',
      $sanitizer->sanitizeWithLocale('Done. It works')
    );
  }

  public function testEmailWithCountryTldRedactedAsContact(): void
  {
    $sanitizer = $this->createSanitizerWithAllowlist();
    $this->assertSame(
      'write me at [contact removed]',
      $sanitizer->sanitizeWithLocale('write me at john.de@gmail.com')
    );
    $this->assertSame(
      'Check https://github.com and write [contact removed]',
      $sanitizer->sanitizeWithLocale('Check https://github.com and write john.de@gmail.com')
    );
    $this->assertSame(
      'Check [link removed] and write [contact removed]',
      $sanitizer->sanitizeWithLocale('Check evil.com and write john.de@gmail.com')
    );
  }

  public function testNonAllowlistedLinkIsRedacted(): void
  {
    $sanitizer = $this->createSanitizerWithAllowlist();
    $this->assertSame(
      'Visit [link removed] for a great deal',
      $sanitizer->sanitizeWithLocale('Visit https://some-random-site.com for a great deal')
    );
  }

  public function testSuffixSpoofingIsBlocked(): void
  {
    // 'evilgithub.com' must NOT match allowlisted 'github.com'
    $sanitizer = $this->createSanitizerWithAllowlist();
    $this->assertSame(
      '[link removed]',
      $sanitizer->sanitizeWithLocale('https://evilgithub.com/path')
    );
  }

  public function testSubdomainSuffixTrickIsBlocked(): void
  {
    // wikipedia.org.evil.com resolves host to 'wikipedia.org.evil.com', not 'wikipedia.org'
    $sanitizer = $this->createSanitizerWithAllowlist();
    $this->assertSame(
      '[link removed]',
      $sanitizer->sanitizeWithLocale('wikipedia.org.evil.com')
    );
    $this->assertSame(
      '[link removed]',
      $sanitizer->sanitizeWithLocale('https://wikipedia.org.evil.com/phish')
    );
  }

  public function testUserinfoSpoofingIsBlocked(): void
  {
    // https://github.com@evil.com resolves host to 'evil.com', not 'github.com'
    $sanitizer = $this->createSanitizerWithAllowlist();
    $this->assertSame(
      '[link removed]',
      $sanitizer->sanitizeWithLocale('https://github.com@evil.com/steal')
    );
  }

  public function testBareDomainsAreRedacted(): void
  {
    $sanitizer = $this->createSanitizerWithAllowlist();
    $this->assertSame(
      'Visit [link removed] for free games',
      $sanitizer->sanitizeWithLocale('Visit evil.com/x for free games')
    );
    $this->assertSame(
      'Visit [link removed] today',
      $sanitizer->sanitizeWithLocale('Visit evil.com today')
    );
    $this->assertSame(
      'Visit [link removed] now',
      $sanitizer->sanitizeWithLocale('Visit www.evil.com now')
    );
  }

  public function testAllowlistedBareDomainsAreKept(): void
  {
    $sanitizer = $this->createSanitizerWithAllowlist();
    $this->assertSame(
      'Check github.com/Catrobat for source',
      $sanitizer->sanitizeWithLocale('Check github.com/Catrobat for source')
    );
    $this->assertSame(
      'Visit www.github.com for code',
      $sanitizer->sanitizeWithLocale('Visit www.github.com for code')
    );
  }

  public function testInvisibleCharactersInBareDomainAreRedacted(): void
  {
    // Evasion using zero-width spaces
    $sanitizer = $this->createSanitizerWithAllowlist();
    $this->assertSame(
      'Visit [link removed]',
      $sanitizer->sanitizeWithLocale("Visit evil\u{200B}.com")
    );
  }

  public function testMultipleLinksPartiallyAllowlisted(): void
  {
    $sanitizer = $this->createSanitizerWithAllowlist();
    $this->assertSame(
      'Code at https://github.com/foo and also [link removed]',
      $sanitizer->sanitizeWithLocale('Code at https://github.com/foo and also https://badactor.xyz/phish')
    );
  }

  public function testAllowlistDisabledByDefaultMatchesMainBehavior(): void
  {
    // Default sanitizer (flag is off by default) should NOT redact arbitrary links or bare domains
    $this->assertSame(
      'Visit https://some-random-site.com for info',
      $this->sanitizer->sanitizeWithLocale('Visit https://some-random-site.com for info')
    );
    $this->assertSame(
      'Visit evil.com/free for info',
      $this->sanitizer->sanitizeWithLocale('Visit evil.com/free for info')
    );
    $this->assertSame(
      'write me at [contact removed] and visit evil.com',
      $this->sanitizer->sanitizeWithLocale('write me at john.de@gmail.com and visit evil.com')
    );
    $this->assertSame(
      'I finished it. At home',
      $this->sanitizer->sanitizeWithLocale('I finished it. At home')
    );
  }

  public function testLapsedCatrobatDomainIsRedacted(): void
  {
    $sanitizer = $this->createSanitizerWithAllowlist();
    $this->assertSame(
      'Old link at [link removed] should not be trusted',
      $sanitizer->sanitizeWithLocale('Old link at https://catrob.at/project/123 should not be trusted')
    );
  }

  public function testAllowlistedLinkWithTrailingPunctuation(): void
  {
    $sanitizer = $this->createSanitizerWithAllowlist();
    $this->assertSame(
      'Check out https://github.com.',
      $sanitizer->sanitizeWithLocale('Check out https://github.com.')
    );
    $this->assertSame(
      '(https://github.com)',
      $sanitizer->sanitizeWithLocale('(https://github.com)')
    );
    $this->assertSame(
      'Visit [link removed].',
      $sanitizer->sanitizeWithLocale('Visit https://some-random-site.com.')
    );
    $this->assertSame(
      'Visit [link removed].',
      $sanitizer->sanitizeWithLocale('Visit evil.com.')
    );
    $this->assertSame(
      'Visit ([link removed])',
      $sanitizer->sanitizeWithLocale('Visit (evil.com)')
    );
  }

  #[Group('unit')]
  public function testOnlyATextOverTwiceTheLimitIsTooLongToSanitize(): void
  {
    $this->assertFalse(TextSanitizer::isTooLongToSanitize(str_repeat('ж', 200), 100));
    $this->assertTrue(TextSanitizer::isTooLongToSanitize(str_repeat('ж', 201), 100));
  }

  public function testCuratedEducationalAndCreditDomainsAreKept(): void
  {
    $sanitizer = $this->createSanitizerWithAllowlist();
    $this->assertSame(
      'University: https://www.tugraz.at/en/home and license https://creativecommons.org/licenses/by-sa/4.0/',
      $sanitizer->sanitizeWithLocale('University: https://www.tugraz.at/en/home and license https://creativecommons.org/licenses/by-sa/4.0/')
    );
    $this->assertSame(
      'Image from https://icons8.com/icons/set/cat and https://openlibrary.org/works/OL1W',
      $sanitizer->sanitizeWithLocale('Image from https://icons8.com/icons/set/cat and https://openlibrary.org/works/OL1W')
    );
  }

  public function testExcludedCatroidAndContactDomainsAreRedacted(): void
  {
    // Dead herokuapp APIs, hijacked domains, blanket TLDs, xkcd, and contact/social sites must not pass
    $sanitizer = $this->createSanitizerWithAllowlist();
    $this->assertSame(
      'Dead API [link removed] and dead host [link removed]',
      $sanitizer->sanitizeWithLocale('Dead API https://cat-fact.herokuapp.com/facts and dead host https://github.net/x')
    );
    $this->assertSame(
      'Hijacked [link removed], [link removed], and [link removed]',
      $sanitizer->sanitizeWithLocale('Hijacked https://linguarobot.io/x, https://recipepuppy.com/y, and https://xkcd.com/327/')
    );
    $this->assertSame(
      'Unlisted edu [link removed] and contact [link removed]',
      $sanitizer->sanitizeWithLocale('Unlisted edu https://random-school.edu/page and contact https://discord.com/channels/1')
    );
  }

  public function testAllowlistFileContainsOnlyValidUniqueExactHosts(): void
  {
    $hosts = require $this->allowlistPath;
    $this->assertIsArray($hosts);
    $this->assertNotEmpty($hosts);

    $seen = [];
    $desktopWikipedia = [];
    $mobileWikipedia = [];
    foreach ($hosts as $host) {
      $this->assertIsString($host);
      $this->assertArrayNotHasKey($host, $seen, sprintf('Duplicate allowlist host "%s"', $host));
      $seen[$host] = true;
      $this->assertSame(strtolower($host), $host, 'Allowlist entries must be lowercase');
      $this->assertStringStartsNotWith('www.', $host, 'Allowlist must omit leading www.');
      $this->assertMatchesRegularExpression('/^[a-z0-9-]+(?:\.[a-z0-9-]+)+$/', $host, 'Allowlist entry must be a plain hostname');

      if (1 === preg_match('/^([a-z-]+)\.m\.wikipedia\.org$/', $host, $matches)) {
        $mobileWikipedia[] = $matches[1];
      } elseif (1 === preg_match('/^([a-z-]+)\.wikipedia\.org$/', $host, $matches)) {
        $desktopWikipedia[] = $matches[1];
      }
    }

    foreach ($desktopWikipedia as $lang) {
      $this->assertContains($lang, $mobileWikipedia, sprintf('Missing mobile host %s.m.wikipedia.org', $lang));
    }
    foreach ($mobileWikipedia as $lang) {
      $this->assertContains($lang, $desktopWikipedia, sprintf('Missing desktop host %s.wikipedia.org', $lang));
    }

    $blockedEntries = [
      'catrob.at',
      'edu',
      'gov',
      'ac.at',
      'ac.uk',
      'ac.jp',
      'discord.com',
      'twitter.com',
      'instagram.com',
      'vk.com',
      'reddit.com',
      'linguarobot.io',
      'recipepuppy.com',
      'xkcd.com',
    ];
    foreach ($blockedEntries as $blocked) {
      $this->assertNotContains($blocked, $hosts);
    }
  }
}
