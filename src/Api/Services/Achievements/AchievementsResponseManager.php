<?php

declare(strict_types=1);

namespace App\Api\Services\Achievements;

use App\Api\Services\Base\AbstractResponseManager;
use App\DB\Entity\User\Achievements\Achievement;
use App\DB\Entity\User\Achievements\UserAchievement;
use OpenAPI\Server\Model\AchievementResponse;
use OpenAPI\Server\Model\AchievementsCountResponse;
use OpenAPI\Server\Model\AchievementsListResponse;
use OpenAPI\Server\Service\SerializerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class AchievementsResponseManager extends AbstractResponseManager
{
  public function __construct(
    private readonly TranslatorInterface $request_translator,
    SerializerInterface $serializer,
    \Psr\Cache\CacheItemPoolInterface $cache,
  ) {
    parent::__construct($request_translator, $serializer, $cache);
  }

  /**
   * Without a locale the texts follow the request (the `hl` cookie or Accept-Language, see LocaleEventListener), not
   * the trait's `en` fallback. sanitizeLocale() is skipped on purpose: it turns eu_ES, pa_IN and yo_NG into en.
   */
  #[\Override]
  public function trans(string $id, array $parameter = [], ?string $locale = null): string
  {
    return $this->request_translator->trans($id, $parameter, 'catroweb', $locale);
  }

  /** For the Content-Language header. */
  #[\Override]
  public function getLocale(): string
  {
    return $this->request_translator->getLocale();
  }

  /**
   * @param Achievement[] $unlocked
   * @param Achievement[] $locked
   */
  public function createAchievementsListResponse(
    array $unlocked,
    array $locked,
    ?UserAchievement $most_recent_user_achievement,
    int $total_count,
    int $unlocked_count,
  ): AchievementsListResponse {
    $unlocked_responses = array_map($this->createAchievementResponse(...), $unlocked);
    $locked_responses = array_map($this->createAchievementResponse(...), $locked);

    $most_recent_response = null;
    $most_recent_unlocked_at = null;
    $show_animation = false;

    if ($most_recent_user_achievement instanceof UserAchievement) {
      $most_recent_achievement = $most_recent_user_achievement->getAchievement();
      $most_recent_id = $most_recent_achievement->getId();
      foreach ($unlocked_responses as $r) {
        if ($r->getId() === $most_recent_id) {
          $most_recent_response = $r;
          break;
        }
      }
      $most_recent_response ??= $this->createAchievementResponse($most_recent_achievement);
      $most_recent_unlocked_at = $most_recent_user_achievement->getUnlockedAt()?->format('Y-m-d');
      $show_animation = !$most_recent_user_achievement->getSeenAt() instanceof \DateTimeInterface;
    }

    return new AchievementsListResponse([
      'unlocked' => array_values($unlocked_responses),
      'locked' => array_values($locked_responses),
      'most_recent' => $most_recent_response,
      'most_recent_unlocked_at' => $most_recent_unlocked_at,
      'show_animation' => $show_animation,
      'total_count' => $total_count,
      'unlocked_count' => $unlocked_count,
    ]);
  }

  /**
   * @param Achievement[] $achievements
   *
   * @return AchievementResponse[]
   */
  public function createAchievementResponseList(array $achievements): array
  {
    return array_values(array_map($this->createAchievementResponse(...), $achievements));
  }

  public function createAchievementsCountResponse(int $count): AchievementsCountResponse
  {
    return new AchievementsCountResponse([
      'count' => $count,
    ]);
  }

  private function createAchievementResponse(Achievement $achievement): AchievementResponse
  {
    return new AchievementResponse([
      'id' => $achievement->getId(),
      'internal_title' => $achievement->getInternalTitle(),
      'title' => $this->trans($achievement->getTitleLtmCode()),
      'description' => $this->trans($achievement->getDescriptionLtmCode()),
      'badge_svg_path' => '/'.$achievement->getBadgeSvgPath(),
      'badge_locked_svg_path' => '/'.$achievement->getBadgeLockedSvgPath(),
      'banner_svg_path' => '/'.$achievement->getBannerSvgPath(),
      'banner_color' => $achievement->getBannerColor(),
    ]);
  }
}
