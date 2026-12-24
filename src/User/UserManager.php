<?php

declare(strict_types=1);

namespace App\User;

use App\DB\Entity\Project\Project;
use App\DB\Entity\RefreshToken;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\User\UserRepository;
use App\Moderation\SuspendedEmails;
use App\Project\ProjectManager;
use App\Security\PasswordGenerator;
use App\Utils\CanonicalFieldsUpdater;
use App\Utils\ElasticsearchPagination;
use App\Utils\TimeUtils;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\ORMException;
use Doctrine\ORM\Query\Expr\Join;
use Elastica\Query\BoolQuery;
use Elastica\Query\QueryString;
use Elastica\Query\Term;
use Elastica\Query\Terms;
use Elastica\Util;
use FOS\ElasticaBundle\Finder\TransformedFinder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\UrlHelper;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;

class UserManager
{
  public const array BLOCKED_CONSENT = ['pending', 'revoked'];

  public function __construct(
    protected CanonicalFieldsUpdater $canonicalFieldsUpdater,
    protected UserPasswordHasherInterface $userPasswordHasher,
    protected EntityManagerInterface $entity_manager,
    #[Autowire(service: 'fos_elastica.finder.app_user')]
    protected TransformedFinder $user_finder,
    protected ProjectManager $project_manager,
    protected UrlHelper $url_helper,
    protected UserRepository $user_repository,
    private readonly SuspendedEmails $suspended_emails,
  ) {
  }

  /**
   * Whether the viewer may read the profile and what belongs to it: followers, studios, projects, achievements.
   * Everybody may read the accounts that the public user lists show. The placeholder of a Scratch author isn't listed,
   * because it is never enabled, but its profile is the page that links to the author on Scratch.
   */
  public function canAccessProfile(User $user, ?User $viewer): bool
  {
    if (!$user->getProfileHidden()
      && ($user->isEnabled() || $user->isScratchUser())
      && !\in_array($user->getConsentStatus(), self::BLOCKED_CONSENT, true)) {
      return true;
    }

    return $viewer instanceof User
      && ($viewer->getId() === $user->getId() || $viewer->hasRole('ROLE_ADMIN') || $viewer->hasRole('ROLE_SUPER_ADMIN'));
  }

  public function isPasswordValid(User $user, string $password): bool
  {
    return $this->userPasswordHasher->isPasswordValid($user, $password);
  }

  /**
   * An unverified account with the email of an OAuth sign-in may have been registered by someone else.
   * Callers only get here when the provider verified that email; the account is then claimed for the sign-in:
   * marked verified, password replaced, other provider links and every refresh token revoked, and the
   * age/parental-consent data reset so the new owner completes registration like a new OAuth user
   * (otherwise the previous holder's parent email could still manage or delete the account).
   * When a parent revoked consent for the account, linking is refused. Verified accounts are left untouched.
   * Replacing the password also rejects every access token issued before the claim (see JWTDecodedEventListener).
   *
   * @throws CustomUserMessageAccountStatusException when the account is unverified and consent was revoked
   */
  public function claimUnverifiedAccountForOAuth(User $user): void
  {
    if ($user->isVerified()) {
      return;
    }

    // Claiming resets the parental-consent data, which would undo a parent's revocation.
    if ('revoked' === $user->getConsentStatus()) {
      throw new CustomUserMessageAccountStatusException('An account with this email exists, but a parent revoked consent for it. It cannot be used to sign in.');
    }

    $user->setVerified(true);
    $user->setOauthUser(true);
    $user->setOauthPasswordCreated(false);
    $user->setPlainPassword(null);
    $user->setPassword(PasswordGenerator::generateRandomPassword());
    $user->setGoogleId(null);
    $user->setGoogleAccessToken(null);
    $user->setFacebookId(null);
    $user->setFacebookAccessToken(null);
    $user->setAppleId(null);
    $user->setAppleAccessToken(null);
    $user->setDateOfBirth(null);
    $user->setMinor(false);
    $user->setConsentStatus('not_required');
    $user->setParentEmail(null);
    $this->revokeRefreshTokens($user->getUserIdentifier());
  }

  private function revokeRefreshTokens(string $username): void
  {
    $this->entity_manager->createQueryBuilder()
      ->delete(RefreshToken::class, 't')
      ->where('t.username = :username')
      ->setParameter('username', $username)
      ->getQuery()
      ->execute()
    ;
  }

  public function updateUser(User $user, bool $andFlush = true): void
  {
    $this->updatePassword($user);
    $this->entity_manager->persist($user);
    if ($andFlush) {
      $this->entity_manager->flush();
    }
  }

  /**
   * @throws ORMException
   */
  public function createUserFromScratch(array $userdata): ?User
  {
    $scratch_user_id = intval($userdata['id']);
    /** @var User|null $user */
    $user = $this->findOneBy(['scratch_user_id' => $scratch_user_id]);

    if (null === $user) {
      $username = $userdata['username'];
      $user = new User();
      $user->setScratchUserId($scratch_user_id);
      $user->setScratchUsername($username);
      $user->setEmail($username.'@localhost');
      $user->setPlainPassword(PasswordGenerator::generateRandomPassword());
      if ($avatar = $userdata['profile']['images']['90x90'] ?? null) {
        $user->setAvatar($avatar);
      }

      $joined = TimeUtils::dateTimeFromScratch($userdata['history']['joined']);
      if ($joined instanceof \DateTime) {
        $user->changeCreatedAt($joined);
      }

      $this->save($user);
      $this->entity_manager->refresh($user);
    }

    return $user;
  }

  public function search(string $query, ?int $limit = 10, int $offset = 0): array
  {
    $project_query = $this->userSearchQuery($query);
    if (null === $project_query) {
      return [];
    }

    return ElasticsearchPagination::find($this->user_finder, $project_query, $limit, $offset);
  }

  /**
   * @return array{items: list<mixed>, has_more: bool}
   */
  public function searchPage(string $query, int $limit = 10, int $offset = 0): array
  {
    $project_query = $this->userSearchQuery($query);
    if (null === $project_query) {
      return ['items' => [], 'has_more' => false];
    }

    return ElasticsearchPagination::findPage($this->user_finder, $project_query, $limit, $offset);
  }

  public function searchCount(string $query): int
  {
    $project_query = $this->userSearchQuery($query);
    if (null === $project_query) {
      return 0;
    }

    $paginator = $this->user_finder->findPaginated($project_query);

    return $paginator->getNbResults();
  }

  public function getUserIDList(): array
  {
    $associative_array = $this->entity_manager->createQueryBuilder()
      ->select('user.id as id')
      ->from(User::class, 'user')
      ->getQuery()
      ->execute()
    ;

    return array_map(static fn (array $value): mixed => $value['id'], $associative_array);
  }

  /**
   * @throws \DateMalformedStringException
   */
  public function getActiveUserIDList(int $years): array
  {
    $result = $this->entity_manager->createQueryBuilder()
      ->select('user.id as id')
      ->from(User::class, 'user')
      ->leftjoin(Project::class, 'project', Join::ON, 'user.id = project.user')
      ->where('user.createdAt <= :date')
      ->setParameter('date', new \DateTime(sprintf('-%d years', $years)))
      ->groupBy('user.id')
      ->having('COUNT(project.id) >= :years')
      ->setParameter('years', $years)
      ->getQuery()
      ->execute()
    ;

    return array_map(static fn (array $value): mixed => $value['id'], $result);
  }

  protected function userSearchQuery(string $query): ?BoolQuery
  {
    $words = preg_split('/\s+/u', trim(Util::escapeTerm($query)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if ([] === $words) {
      return null;
    }

    $query = implode(' ', array_map(static fn (string $word): string => $word.'*', $words));

    $query_string = new QueryString();
    $query_string->setQuery($query);
    $query_string->setFields(['id', 'username^3']);
    $query_string->setAnalyzeWildcard();
    $query_string->setDefaultOperator('AND');

    $bool_query = new BoolQuery();
    $bool_query->addMust($query_string);
    $bool_query->addFilter(new Term(['verified' => true]));
    $bool_query->addFilter(new Term(['profile_hidden' => false]));
    // Same visibility as the user list and leaderboard: children without parental consent aren't discoverable.
    // Negative filters on purpose: documents indexed before these fields existed still match until the reindex.
    $bool_query->addMustNot(new Term(['enabled' => false]));
    $bool_query->addMustNot(new Terms('consent_status', ['pending', 'revoked']));

    return $bool_query;
  }

  public function updatePassword(User $user): void
  {
    $plainPassword = $user->getPlainPassword();

    if (null === $plainPassword) {
      return;
    }

    $user->setPassword($this->userPasswordHasher->hashPassword($user, $plainPassword));
    // Hash once: a later updateUser() must not re-hash it and count as another credential change.
    $user->setPlainPassword(null);
  }

  public function findUserByUsername(string $username): ?User
  {
    return $this->findOneBy([
      'usernameCanonical' => $this->canonicalFieldsUpdater->canonicalizeUsername($username),
    ]);
  }

  public function findUserByEmail(string $email): ?User
  {
    return $this->findOneBy([
      'emailCanonical' => $this->canonicalFieldsUpdater->canonicalizeEmail($email),
    ]);
  }

  /** Whether the email belonged to a suspended account that was deleted: no new account may use it. */
  public function isEmailSuspended(string $email): bool
  {
    return $this->suspended_emails->contains($email);
  }

  public function findUserByUsernameOrEmail(string $usernameOrEmail): ?User
  {
    if (1 === preg_match('/^.+@\S+\.\S+$/', $usernameOrEmail)) {
      $user = $this->findUserByEmail($usernameOrEmail);
      if ($user instanceof User) {
        return $user;
      }
    }

    return $this->findUserByUsername($usernameOrEmail);
  }

  /**
   * @return array<User>
   */
  public function findAll(): array
  {
    return $this->user_repository->findAll();
  }

  public function findBy(array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null): array
  {
    return $this->user_repository->findBy($criteria, $orderBy, $limit, $offset);
  }

  public function findOneBy(array $criteria, ?array $orderBy = null): ?User
  {
    return $this->user_repository->findOneBy($criteria, $orderBy);
  }

  public function find(mixed $id): ?User
  {
    return $this->user_repository->find($id);
  }

  public function create(): User
  {
    return new User();
  }

  public function save(User $entity, bool $andFlush = true): void
  {
    $this->updatePassword($entity);
    $this->entity_manager->persist($entity);
    if ($andFlush) {
      $this->entity_manager->flush();
    }
  }

  public function delete(User $entity, bool $andFlush = true): void
  {
    // Refresh tokens are keyed by username: left behind, they would sign in a later account with the same name.
    $this->revokeRefreshTokens($entity->getUserIdentifier());
    $this->entity_manager->remove($entity);
    if ($andFlush) {
      $this->entity_manager->flush();
    }
  }

  public function getConnection(): Connection
  {
    return $this->entity_manager->getConnection();
  }
}
