<?php

declare(strict_types=1);

/**
 * Allowlist of trusted link hosts for user-generated text (comments, project descriptions, studio texts).
 *
 * Rules:
 *   - Exact match on the parsed host (lowercased, trailing dot removed, leading www. stripped).
 *   - No suffix or wildcard subdomain matching: a subdomain only passes if it is on the list itself.
 *   - The userinfo trick (https://wikipedia.org@evil.com) resolves to 'evil.com' – not matched.
 *
 * When the link allowlist is enabled, any link whose host is NOT in this list is replaced with [link removed].
 * Seeded from Catroid's trustedDomains.json with dead/API-only/social-contact hosts and lapsed catrob.at removed.
 *
 * @see https://github.com/Catrobat/Catroweb/issues/7388
 *
 * @return string[]
 */
return [
  // Catrobat ecosystem (lapsed catrob.at intentionally omitted; see #7373)
  'catrobat.org',
  'share.catrobat.org',
  'developer.catrobat.org',
  'play.catrobat.org',
  'wiki.catrobat.org',
  'pocketcode.org',

  // Coding, open source and academic institution (exact hosts only; no blanket .edu or ac.at)
  'scratch.mit.edu',
  'tugraz.at',
  'github.com',
  'gitlab.com',
  'codeberg.org',

  // Video tutorials and showcases
  'youtube.com',
  'm.youtube.com',
  'youtu.be',

  // Wikimedia foundation and sister projects
  'wikipedia.org',
  'wiktionary.org',
  'wikiquote.org',
  'wikibooks.org',
  'wikisource.org',
  'wikinews.org',
  'wikiversity.org',
  'wikivoyage.org',
  'wikimedia.org',
  'commons.wikimedia.org',
  'mediawiki.org',
  'wikidata.org',
  'wikimediafoundation.org',

  // Wikipedia language editions matching active Catroweb locales (+ Simple English)
  'ar.wikipedia.org',
  'az.wikipedia.org',
  'bg.wikipedia.org',
  'bn.wikipedia.org',
  'bs.wikipedia.org',
  'ca.wikipedia.org',
  'cs.wikipedia.org',
  'da.wikipedia.org',
  'de.wikipedia.org',
  'el.wikipedia.org',
  'en.wikipedia.org',
  'es.wikipedia.org',
  'eu.wikipedia.org',
  'fa.wikipedia.org',
  'fi.wikipedia.org',
  'fr.wikipedia.org',
  'gl.wikipedia.org',
  'gu.wikipedia.org',
  'he.wikipedia.org',
  'hi.wikipedia.org',
  'hr.wikipedia.org',
  'hu.wikipedia.org',
  'id.wikipedia.org',
  'it.wikipedia.org',
  'ja.wikipedia.org',
  'ka.wikipedia.org',
  'kk.wikipedia.org',
  'kn.wikipedia.org',
  'ko.wikipedia.org',
  'lt.wikipedia.org',
  'mk.wikipedia.org',
  'ml.wikipedia.org',
  'ms.wikipedia.org',
  'nl.wikipedia.org',
  'no.wikipedia.org',
  'pa.wikipedia.org',
  'pl.wikipedia.org',
  'pt.wikipedia.org',
  'ro.wikipedia.org',
  'ru.wikipedia.org',
  'si.wikipedia.org',
  'simple.wikipedia.org',
  'sk.wikipedia.org',
  'sl.wikipedia.org',
  'sq.wikipedia.org',
  'sr.wikipedia.org',
  'sv.wikipedia.org',
  'sw.wikipedia.org',
  'ta.wikipedia.org',
  'te.wikipedia.org',
  'th.wikipedia.org',
  'tl.wikipedia.org',
  'tr.wikipedia.org',
  'uk.wikipedia.org',
  'ur.wikipedia.org',
  'uz.wikipedia.org',
  'vi.wikipedia.org',
  'zh.wikipedia.org',

  // Common mobile Wikipedia hosts
  'en.m.wikipedia.org',
  'de.m.wikipedia.org',
  'es.m.wikipedia.org',
  'fr.m.wikipedia.org',
  'pt.m.wikipedia.org',
  'ru.m.wikipedia.org',

  // Licenses and asset attribution
  'creativecommons.org',
  'pixabay.com',
  'pexels.com',
  'icons8.com',
  'thenounproject.com',

  // Live educational, museum, library and reference targets (from Catroid trustedDomains.json)
  'openlibrary.org',
  'openfoodfacts.org',
  'world.openfoodfacts.org',
  'worldbank.org',
  'worldometers.info',
  'iucnredlist.org',
  'musicbrainz.org',
  'britishmuseum.org',
  'harvardartmuseums.org',
  'cooperhewitt.org',
  'bl.uk',
  'merriam-webster.com',
  'languagetool.org',
  'xkcd.com',
];
