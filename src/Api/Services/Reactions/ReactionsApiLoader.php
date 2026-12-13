<?php

declare(strict_types=1);

namespace App\Api\Services\Reactions;

use App\Api\Services\Base\AbstractApiLoader;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\ProjectLike;
use App\DB\Entity\User\User;
use App\Project\ProjectLikeService;
use App\Project\ProjectManager;

class ReactionsApiLoader extends AbstractApiLoader
{
  public function __construct(
    private readonly ProjectManager $project_manager,
    private readonly ProjectLikeService $project_like_service,
  ) {
  }

  /**
   * To read the reactions: whoever may open the project page, the owner and admins.
   */
  public function findProjectIfReadableByCurrentUser(string $id): ?Project
  {
    return $this->project_manager->findProjectIfReadableByCurrentUser($id);
  }

  /**
   * To react: whoever may open the project page, like for a comment.
   */
  public function findProjectIfVisibleToCurrentUser(string $id): ?Project
  {
    return $this->project_manager->findProjectIfVisibleToCurrentUser($id);
  }

  /**
   * To take a reaction back: possible for hidden projects too, like deleting a comment, but only for those who reacted.
   * For everybody else a hidden project looks like one that doesn't exist.
   */
  public function findProjectToRemoveReaction(string $id, User $user): ?Project
  {
    if ([] !== $this->getUserReactions($id, $user)) {
      return $this->project_manager->find($id);
    }

    return $this->findProjectIfVisibleToCurrentUser($id);
  }

  /**
   * Get reaction counts by type for a project.
   *
   * @return array{total: int, thumbs_up: int, smile: int, love: int, wow: int, active_types: string[]}
   */
  public function getReactionCounts(string $project_id): array
  {
    $counts_by_type = $this->project_like_service->getReactionCountsByType($project_id);

    $counts = [
      'total' => array_sum($counts_by_type),
      'thumbs_up' => $counts_by_type[ProjectLike::TYPE_THUMBS_UP] ?? 0,
      'smile' => $counts_by_type[ProjectLike::TYPE_SMILE] ?? 0,
      'love' => $counts_by_type[ProjectLike::TYPE_LOVE] ?? 0,
      'wow' => $counts_by_type[ProjectLike::TYPE_WOW] ?? 0,
    ];

    $active_types = [];
    foreach (array_keys($counts_by_type) as $type_id) {
      $name = ProjectLike::$TYPE_NAMES[$type_id] ?? '';
      if ('' !== $name) {
        $active_types[] = $name;
      }
    }
    $counts['active_types'] = $active_types;

    return $counts;
  }

  /**
   * Get the current user's reactions to a project.
   *
   * @return string[] Array of reaction type names (e.g., ['thumbs_up', 'love'])
   */
  public function getUserReactions(string $project_id, User $user): array
  {
    $user_id = $user->getId();
    if (null === $user_id) {
      return [];
    }

    $likes = $this->project_like_service->findUserLikes($project_id, $user_id);

    return array_map(
      static fn (ProjectLike $like): string => ProjectLike::$TYPE_NAMES[$like->getType()] ?? '',
      $likes
    );
  }

  /**
   * Check if a user has a specific reaction on a project.
   */
  public function hasReaction(string $project_id, User $user, int $type): bool
  {
    $user_id = $user->getId();
    if (null === $user_id) {
      return false;
    }

    $likes = $this->project_like_service->findUserLikes($project_id, $user_id);

    return array_any($likes, fn ($like): bool => $like->getType() === $type);
  }

  /**
   * Get paginated list of users who reacted to a project.
   *
   * @return array{data: array, next_cursor: ?string, has_more: bool}
   */
  public function getReactionUsersPaginated(string $project_id, ?int $type, int $limit, ?string $cursor): array
  {
    return $this->project_like_service->getReactionUsersPaginated($project_id, $type, $limit, $cursor);
  }
}
