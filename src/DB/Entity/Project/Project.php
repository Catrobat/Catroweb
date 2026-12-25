<?php

declare(strict_types=1);

namespace App\DB\Entity\Project;

use App\DB\Entity\Flavor;
use App\DB\Entity\Project\Remix\ProjectRemixBackwardRelation;
use App\DB\Entity\Project\Remix\ProjectRemixRelation;
use App\DB\Entity\Project\Scratch\ScratchProjectRemixRelation;
use App\DB\Entity\Translation\ProjectCustomTranslation;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\Notifications\LikeNotification;
use App\DB\Entity\User\Notifications\NewProjectNotification;
use App\DB\Entity\User\Notifications\RemixNotification;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Project\ProjectRepository;
use App\DB\Generator\MyUuidGenerator;
use App\Utils\TimeUtils;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Table(name: 'program')]
#[ORM\Index(name: 'rand_idx', columns: ['rand'])]
#[ORM\Index(name: 'uploaded_at_idx', columns: ['uploaded_at'])]
#[ORM\Index(name: 'views_idx', columns: ['views'])]
#[ORM\Index(name: 'downloads_idx', columns: ['downloads'])]
#[ORM\Index(name: 'name_idx', columns: ['name'])]
#[ORM\Index(name: 'user_idx', columns: ['user_id'])]
#[ORM\Index(name: 'language_version_idx', columns: ['language_version'])]
#[ORM\Index(name: 'visible_idx', columns: ['visible'])]
#[ORM\Index(name: 'private_idx', columns: ['private'])]
#[ORM\Index(name: 'debug_build_idx', columns: ['debug_build'])]
#[ORM\Index(name: 'flavor_idx', columns: ['flavor'])]
#[ORM\Index(name: 'program_listing_idx', columns: ['visible', 'auto_hidden', 'private', 'debug_build', 'uploaded_at'])]
#[ORM\Index(name: 'program_popularity_idx', columns: ['visible', 'auto_hidden', 'private', 'debug_build', 'popularity'])]
#[ORM\Index(name: 'has_missing_files_idx', columns: ['has_missing_files'])]
#[ORM\HasLifecycleCallbacks]
#[ORM\Entity(repositoryClass: ProjectRepository::class)]
class Project implements \Stringable
{
  final public const int INITIAL_VERSION = 1;

  /** not_for_kids set by a moderator (0 safe, 1 flagged by the owner): the owner can't lift it. */
  final public const int NOT_FOR_KIDS_MODERATOR = 2;

  /** The browser player (player/) loads projects from this Catrobat language version on, as the app does. */
  final public const string PLAYER_MIN_LANGUAGE_VERSION = '0.9';

  #[ORM\Id]
  #[ORM\Column(name: 'id', type: Types::GUID)]
  #[ORM\GeneratedValue(strategy: 'CUSTOM')]
  #[ORM\CustomIdGenerator(class: MyUuidGenerator::class)]
  protected ?string $id = null;

  #[ORM\Column(type: Types::STRING, length: 300)]
  protected string $name;

  #[ORM\Column(type: Types::TEXT, nullable: true)]
  protected ?string $description = null;

  #[ORM\Column(type: Types::TEXT, nullable: true)]
  protected ?string $credits = null;

  #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
  protected int $version = self::INITIAL_VERSION;

  #[ORM\Column(type: Types::INTEGER, unique: true, nullable: true)]
  protected ?int $scratch_id = null;

  /** ScratchToCatrobatConverter::VERSION that made this copy; null for copies made before versions were stored */
  #[ORM\Column(type: Types::SMALLINT, nullable: true)]
  protected ?int $scratch_converter_version = null;

  /**
   * The user owning this Program. If this User gets deleted, this Program gets deleted as well.
   */
  #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false)]
  #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'projects')]
  protected ?User $user = null;

  /**
   * The UserComments commenting this Program. If this Program gets deleted, these UserComments get deleted as well.
   *
   * @var Collection<int, UserComment>
   */
  #[ORM\OneToMany(targetEntity: UserComment::class, mappedBy: 'project', cascade: ['remove'], fetch: 'EXTRA_LAZY')]
  protected Collection $comments;

  /**
   * The LikeNotifications mentioning this Program. If this Program gets deleted,
   * these LikeNotifications get deleted as well.
   *
   * @var Collection<int, LikeNotification>
   */
  #[ORM\OneToMany(targetEntity: LikeNotification::class, mappedBy: 'project', cascade: ['remove'], fetch: 'EXTRA_LAZY')]
  protected Collection $like_notification_mentions;

  /**
   * The NewProjectNotification mentioning this Program as a new Program.
   * If this Program gets deleted, these NewProgramNotifications get deleted as well.
   *
   * @var Collection<int, NewProjectNotification>
   */
  #[ORM\OneToMany(targetEntity: NewProjectNotification::class, mappedBy: 'project', cascade: ['remove'], fetch: 'EXTRA_LAZY')]
  protected Collection $new_program_notification_mentions;

  /**
   * RemixNotifications which are triggered when this Program (child) is created as a remix of
   *  another one (parent). If this Program gets deleted, all those RemixNotifications get deleted as well.
   *
   * @var Collection<int, RemixNotification>
   */
  #[ORM\OneToMany(targetEntity: RemixNotification::class, mappedBy: 'remix_program', cascade: ['remove'], fetch: 'EXTRA_LAZY')]
  protected Collection $remix_notification_mentions_as_child;

  /**
   * RemixNotifications mentioning this Program as a parent Program of a new remix Program (child).
   * If this Program gets deleted, all RemixNotifications mentioning this program get deleted as well.
   *
   * @var Collection<int, RemixNotification>
   */
  #[ORM\OneToMany(targetEntity: RemixNotification::class, mappedBy: 'project', cascade: ['remove'], fetch: 'EXTRA_LAZY')]
  protected Collection $remix_notification_mentions_as_parent;

  /**
   * @var Collection<int, Tag>
   */
  #[ORM\JoinTable(name: 'program_tag')]
  #[ORM\JoinColumn(name: 'program_id', referencedColumnName: 'id')]
  #[ORM\InverseJoinColumn(name: 'tag_id', referencedColumnName: 'id')]
  #[ORM\ManyToMany(targetEntity: Tag::class, inversedBy: 'projects', fetch: 'EXTRA_LAZY')]
  protected Collection $tags;

  /**
   * @var Collection<int, Extension>
   */
  #[ORM\JoinTable(name: 'program_extension')]
  #[ORM\JoinColumn(name: 'program_id', referencedColumnName: 'id')]
  #[ORM\InverseJoinColumn(name: 'extension_id', referencedColumnName: 'id')]
  #[ORM\ManyToMany(targetEntity: Extension::class, inversedBy: 'projects', fetch: 'EXTRA_LAZY')]
  protected Collection $extensions;

  #[ORM\Column(type: Types::INTEGER)]
  protected int $views = 0;

  #[ORM\Column(type: Types::INTEGER)]
  protected int $downloads = 0;

  #[ORM\Column(type: Types::DATETIME_MUTABLE)]
  protected \DateTime $uploaded_at;

  #[ORM\Column(type: Types::DATETIME_MUTABLE)]
  protected \DateTime $last_modified_at;

  #[ORM\Column(type: Types::STRING, options: ['default' => '0'])]
  protected string $language_version = '0';

  /**
   * New name in android: applicationVersion.
   */
  #[ORM\Column(type: Types::STRING, options: ['default' => ''])]
  protected string $catrobat_version_name = '';

  #[ORM\Column(type: Types::STRING, options: ['default' => ''])]
  protected string $upload_ip = '';

  #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
  protected bool $visible = true;

  #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
  protected bool $auto_hidden = false;

  /** Since when auto_hidden is set; catro:moderation:purge-hidden deletes moderated content 14 days after it. */
  #[ORM\Column(name: 'auto_hidden_at', type: Types::DATETIME_MUTABLE, nullable: true)]
  protected ?\DateTime $auto_hidden_at = null;

  #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
  protected bool $private = false;

  #[ORM\Column(type: Types::STRING, options: ['default' => Flavor::POCKETCODE])]
  protected ?string $flavor = Flavor::POCKETCODE;

  #[ORM\Column(type: Types::STRING, options: ['default' => ''])]
  protected string $upload_language = '';

  #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
  protected int $filesize = 0;

  #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
  protected bool $remix_root = true;

  #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
  protected ?\DateTime $remix_migrated_at = null;

  /**
   * @var Collection<int, ProjectRemixRelation>
   */
  #[ORM\OneToMany(targetEntity: ProjectRemixRelation::class, mappedBy: 'descendant', cascade: ['persist', 'remove'], orphanRemoval: true)]
  protected Collection $catrobat_remix_ancestor_relations;

  /**
   * @var Collection<int, ProjectRemixBackwardRelation>
   */
  #[ORM\OneToMany(targetEntity: ProjectRemixBackwardRelation::class, mappedBy: 'child', cascade: ['persist', 'remove'], orphanRemoval: true)]
  protected Collection $catrobat_remix_backward_parent_relations;

  /**
   * @var Collection<int, ProjectRemixRelation>
   */
  #[ORM\OneToMany(targetEntity: ProjectRemixRelation::class, mappedBy: 'ancestor', cascade: ['persist', 'remove'], orphanRemoval: true)]
  protected Collection $catrobat_remix_descendant_relations;

  /**
   * @var Collection<int, ProjectRemixBackwardRelation>
   */
  #[ORM\OneToMany(targetEntity: ProjectRemixBackwardRelation::class, mappedBy: 'parent', cascade: ['persist', 'remove'], orphanRemoval: true)]
  protected Collection $catrobat_remix_backward_child_relations;

  /**
   * @var Collection<int, ScratchProjectRemixRelation>
   */
  #[ORM\OneToMany(targetEntity: ScratchProjectRemixRelation::class, mappedBy: 'catrobat_child', cascade: ['persist', 'remove'], orphanRemoval: true)]
  protected Collection $scratch_remix_parent_relations;

  /**
   * @var Collection<int, ProjectLike>
   */
  #[ORM\OneToMany(targetEntity: ProjectLike::class, mappedBy: 'project', cascade: ['persist', 'remove'], orphanRemoval: true, fetch: 'EXTRA_LAZY')]
  protected Collection $likes;

  #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
  protected bool $approved = false;

  #[ORM\JoinColumn(name: 'approved_by_user', referencedColumnName: 'id', nullable: true)]
  #[ORM\ManyToOne(targetEntity: User::class)]
  protected ?User $approved_by_user = null;

  #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
  protected bool $storage_protected = false;

  #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
  protected bool $debug_build = false;

  #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
  protected int $rand = 0;

  #[ORM\Column(type: Types::FLOAT, options: ['default' => '0'])]
  protected float $popularity = 0.0;

  /**
   * @var Collection<int, ProjectCustomTranslation>
   */
  #[ORM\OneToMany(targetEntity: ProjectCustomTranslation::class, mappedBy: 'project', cascade: ['remove'])]
  private Collection $custom_translations;

  /**
   * @var Collection<int, ProjectCodeStatistics>
   */
  #[ORM\OneToMany(targetEntity: ProjectCodeStatistics::class, mappedBy: 'project', cascade: ['remove'], fetch: 'EXTRA_LAZY')]
  #[ORM\OrderBy(['created_at' => \SortDirection::Descending])]
  private Collection $code_statistics;

  #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
  protected int $not_for_kids = 0;

  #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
  protected bool $has_missing_files = false;

  /**
   * Optional owner-chosen short name for the project URL (/project/{slug}); rules in ProjectsRequestValidator.
   */
  #[ORM\Column(type: Types::STRING, length: 50, unique: true, nullable: true)]
  protected ?string $slug = null;

  /**
   * No ORM entry.
   */
  private bool $should_invalidate_translation_cache = false;

  public function __construct()
  {
    $this->comments = new ArrayCollection();
    $this->like_notification_mentions = new ArrayCollection();
    $this->new_program_notification_mentions = new ArrayCollection();
    $this->remix_notification_mentions_as_child = new ArrayCollection();
    $this->remix_notification_mentions_as_parent = new ArrayCollection();
    $this->tags = new ArrayCollection();
    $this->extensions = new ArrayCollection();
    $this->catrobat_remix_ancestor_relations = new ArrayCollection();
    $this->catrobat_remix_backward_parent_relations = new ArrayCollection();
    $this->catrobat_remix_descendant_relations = new ArrayCollection();
    $this->catrobat_remix_backward_child_relations = new ArrayCollection();
    $this->scratch_remix_parent_relations = new ArrayCollection();
    $this->likes = new ArrayCollection();
    $this->custom_translations = new ArrayCollection();
    $this->code_statistics = new ArrayCollection();
  }

  #[\Override]
  public function __toString(): string
  {
    return $this->name.' (#'.$this->id.')';
  }

  public function setApprovedByUser(?User $approved_by_user): void
  {
    $this->approved_by_user = $approved_by_user;
  }

  public function getApprovedByUser(): ?User
  {
    return $this->approved_by_user;
  }

  /**
   * @throws \Exception
   */
  #[ORM\PreUpdate]
  public function updateLastModifiedTimestamp(): void
  {
    $this->setLastModifiedAt(TimeUtils::getDateTime());
  }

  /**
   * @throws \Exception
   *
   * @psalm-suppress RedundantPropertyInitializationCheck
   */
  #[ORM\PrePersist]
  public function updateTimestamps(): void
  {
    $this->updateLastModifiedTimestamp();
    if (!isset($this->uploaded_at)) { // typed and unset until setUploadedAt(); the getter would throw
      $this->setUploadedAt(new \DateTime('now', new \DateTimeZone('UTC')));
    }
  }

  #[ORM\PrePersist]
  public function setInitialVersion(): void
  {
    $this->version = self::INITIAL_VERSION;
  }

  public function isInitialVersion(): bool
  {
    return self::INITIAL_VERSION === $this->version;
  }

  public function getId(): ?string
  {
    return $this->id;
  }

  public function setName(string $name): Project
  {
    $this->name = $name;
    $this->should_invalidate_translation_cache = true;

    return $this;
  }

  public function getName(): string
  {
    return $this->name;
  }

  public function setDescription(?string $description): Project
  {
    $this->description = $description;
    $this->should_invalidate_translation_cache = true;

    return $this;
  }

  public function getDescription(): ?string
  {
    return $this->description;
  }

  public function setCredits(?string $credits): Project
  {
    $this->credits = $credits;
    $this->should_invalidate_translation_cache = true;

    return $this;
  }

  public function getCredits(): ?string
  {
    return $this->credits;
  }

  public function setViews(int $views): Project
  {
    $this->views = $views;

    return $this;
  }

  public function getViews(): int
  {
    return $this->views;
  }

  public function setVersion(int $version): Project
  {
    $this->version = $version;

    return $this;
  }

  public function incrementVersion(): Project
  {
    ++$this->version;

    return $this;
  }

  public function getVersion(): int
  {
    return $this->version;
  }

  public function setDownloads(int $downloads): Project
  {
    $this->downloads = $downloads;

    return $this;
  }

  public function getDownloads(): int
  {
    return $this->downloads;
  }

  public function setUploadedAt(\DateTime $uploadedAt): Project
  {
    $this->uploaded_at = $uploadedAt;

    return $this;
  }

  public function getUploadedAt(): \DateTime
  {
    return $this->uploaded_at;
  }

  public function setLastModifiedAt(\DateTime $lastModifiedAt): Project
  {
    $this->last_modified_at = $lastModifiedAt;

    return $this;
  }

  public function getLastModifiedAt(): \DateTime
  {
    return $this->last_modified_at;
  }

  public function setRemixMigratedAt(?\DateTime $remix_migrated_at): Project
  {
    $this->remix_migrated_at = $remix_migrated_at;

    return $this;
  }

  public function getRemixMigratedAt(): ?\DateTime
  {
    return $this->remix_migrated_at;
  }

  /**
   * Sets the user owning this Program.
   */
  public function setUser(?User $user = null): Project
  {
    $this->user = $user;

    return $this;
  }

  /**
   * Returns the user owning this Program.
   */
  public function getUser(): ?User
  {
    return $this->user;
  }

  public function getUsernameString(): string
  {
    return $this->user->getUserIdentifier();
  }

  public function getComments(): Collection
  {
    return $this->comments;
  }

  public function setComments(Collection $comments): void
  {
    $this->comments = $comments;
  }

  public function setLanguageVersion(string $languageVersion): Project
  {
    $this->language_version = $languageVersion;

    return $this;
  }

  public function getLanguageVersion(): string
  {
    return $this->language_version;
  }

  public function setCatrobatVersionName(string $catrobat_version_name): Project
  {
    $this->catrobat_version_name = $catrobat_version_name;

    return $this;
  }

  public function getCatrobatVersionName(): string
  {
    return $this->catrobat_version_name;
  }

  public function setUploadIp(string $uploadIp): Project
  {
    $this->upload_ip = $uploadIp;

    return $this;
  }

  public function getUploadIp(): string
  {
    return $this->upload_ip;
  }

  public function setVisible(bool $visible): Project
  {
    $this->visible = $visible;

    return $this;
  }

  public function getAutoHidden(): bool
  {
    return $this->auto_hidden;
  }

  public function getAutoHiddenAt(): ?\DateTime
  {
    return $this->auto_hidden_at;
  }

  public function setAutoHidden(bool $auto_hidden): Project
  {
    if ($auto_hidden !== $this->auto_hidden) {
      $this->auto_hidden_at = $auto_hidden ? new \DateTime() : null;
    }

    $this->auto_hidden = $auto_hidden;

    return $this;
  }

  public function setPrivate(bool $private): Project
  {
    $this->private = $private;

    return $this;
  }

  public function getPrivate(): bool
  {
    return $this->private;
  }

  public function getVisible(): bool
  {
    return $this->visible;
  }

  public function setUploadLanguage(string $uploadLanguage): Project
  {
    $this->upload_language = $uploadLanguage;

    return $this;
  }

  public function getUploadLanguage(): string
  {
    return $this->upload_language;
  }

  public function setFilesize(int $filesize): Project
  {
    $this->filesize = $filesize;

    return $this;
  }

  public function getFilesize(): int
  {
    return $this->filesize;
  }

  public function setApproved(bool $approved): void
  {
    $this->approved = $approved;
  }

  public function getApproved(): bool
  {
    return $this->approved;
  }

  public function isStorageProtected(): bool
  {
    return $this->storage_protected;
  }

  public function setStorageProtected(bool $storage_protected): void
  {
    $this->storage_protected = $storage_protected;
  }

  public function isVisible(): bool
  {
    return $this->visible;
  }

  public function setId(string $id): void
  {
    $this->id = $id;
  }

  public function getFlavor(): ?string
  {
    return $this->flavor;
  }

  public function setFlavor(?string $flavor): void
  {
    $this->flavor = $flavor;
  }

  public function addTag(Tag $tag): void
  {
    if ($this->tags->contains($tag)) {
      return;
    }

    $this->tags->add($tag);
  }

  public function removeTag(Tag $tag): void
  {
    $this->tags->removeElement($tag);
  }

  public function addExtension(Extension $extension): void
  {
    if ($this->extensions->contains($extension)) {
      return;
    }

    $this->extensions->add($extension);
  }

  public function removeExtension(Extension $extension): void
  {
    $this->extensions->removeElement($extension);
  }

  public function removeAllExtensions(): void
  {
    foreach ($this->extensions as $extension) {
      $this->removeExtension($extension);
    }
  }

  public function setRemixRoot(bool $is_remix_root): void
  {
    $this->remix_root = $is_remix_root;
  }

  public function isRemixRoot(): bool
  {
    return $this->remix_root;
  }

  public function getCatrobatRemixAncestorRelations(): Collection
  {
    return $this->catrobat_remix_ancestor_relations;
  }

  public function getCatrobatRemixBackwardParentRelations(): Collection
  {
    return $this->catrobat_remix_backward_parent_relations;
  }

  public function getCatrobatRemixDescendantRelations(): Collection
  {
    return $this->catrobat_remix_descendant_relations;
  }

  public function getCatrobatRemixDescendantIds(): array
  {
    $relations = $this->getCatrobatRemixDescendantRelations()->getValues();

    return array_unique(array_map(static fn (ProjectRemixRelation $ra): string => $ra->getDescendantId(), $relations));
  }

  public function getScratchRemixParentRelations(): Collection
  {
    return $this->scratch_remix_parent_relations;
  }

  public function getLikes(): Collection
  {
    return $this->likes;
  }

  public function setLikes(Collection $likes): void
  {
    $this->likes = $likes;
  }

  public function getTags(): Collection
  {
    return $this->tags;
  }

  public function getExtensions(): Collection
  {
    return $this->extensions;
  }

  public function getExtensionsString(): string
  {
    $extensions = [];
    foreach ($this->extensions as $program_extension) {
      /* @var Extension $program_extension */
      $extensions[] = $program_extension->getInternalTitle();
    }

    return implode(', ', $extensions);
  }

  public function getTagsString(): string
  {
    $tags = [];
    foreach ($this->tags as $program_tag) {
      /* @var Tag $program_tag */
      $tags[] = $program_tag->getInternalTitle();
    }

    return implode(', ', $tags);
  }

  public function isDebugBuild(): bool
  {
    return $this->debug_build;
  }

  public function setDebugBuild(bool $debug_build): void
  {
    $this->debug_build = $debug_build;
  }

  /**
   * Returns the LikeNotifications mentioning this Program.
   */
  public function getLikeNotificationMentions(): Collection
  {
    return $this->like_notification_mentions;
  }

  /**
   * Sets the LikeNotifications mentioning this Program.
   */
  public function setLikeNotificationMentions(Collection $like_notification_mentions): void
  {
    $this->like_notification_mentions = $like_notification_mentions;
  }

  /**
   * Returns the NewProjectNotification mentioning this Program as a new Program.
   */
  public function getNewProgramNotificationMentions(): Collection
  {
    return $this->new_program_notification_mentions;
  }

  /**
   * Sets the NewProgramNotifications mentioning this Program as a new Program.
   */
  public function setNewProgramNotificationMentions(Collection $new_program_notification_mentions): void
  {
    $this->new_program_notification_mentions = $new_program_notification_mentions;
  }

  /**
   * Returns the RemixNotifications which are triggered when this Program (child) is created as a remix of
   * another one (parent).
   */
  public function getRemixNotificationMentionsAsChild(): Collection
  {
    return $this->remix_notification_mentions_as_child;
  }

  /**
   * Sets theRemixNotifications which are triggered when this Program (child) is created as a remix of
   * another one (parent).
   */
  public function setRemixNotificationMentionsAsChild(Collection $remix_notification_mentions_as_child): void
  {
    $this->remix_notification_mentions_as_child = $remix_notification_mentions_as_child;
  }

  /**
   * Returns the RemixNotifications mentioning this Program as a parent Program of a new remix Program (child).
   */
  public function getRemixNotificationMentionsAsParent(): Collection
  {
    return $this->remix_notification_mentions_as_parent;
  }

  /**
   * Sets the RemixNotifications mentioning this Program as a parent Program of a new remix Program (child).
   */
  public function setRemixNotificationMentionsAsParent(Collection $remix_notification_mentions_as_parent): void
  {
    $this->remix_notification_mentions_as_parent = $remix_notification_mentions_as_parent;
  }

  public function isExample(): bool
  {
    return false;
  }

  public function getImageType(): string
  {
    return '';
  }

  public function getProject(): ?Project
  {
    return $this;
  }

  public function setScratchId(?int $scratch_id): void
  {
    $this->scratch_id = $scratch_id;
  }

  public function getScratchId(): ?int
  {
    return $this->scratch_id;
  }

  public function setScratchConverterVersion(?int $scratch_converter_version): void
  {
    $this->scratch_converter_version = $scratch_converter_version;
  }

  public function getScratchConverterVersion(): ?int
  {
    return $this->scratch_converter_version;
  }

  public function isScratchProgram(): bool
  {
    return null !== $this->scratch_id;
  }

  public function getCustomTranslations(): Collection
  {
    return $this->custom_translations;
  }

  public function getRand(): int
  {
    return $this->rand;
  }

  public function setRand(int $rand): Project
  {
    $this->rand = $rand;

    return $this;
  }

  public function shouldInvalidateTranslationCache(): bool
  {
    return $this->should_invalidate_translation_cache;
  }

  public function getPopularity(): float
  {
    return $this->popularity;
  }

  public function setPopularity(float $popularity): Project
  {
    $this->popularity = $popularity;

    return $this;
  }

  public function getNotForKids(): int
  {
    return $this->not_for_kids;
  }

  public function setNotForKids(int $not_for_kids): Project
  {
    $this->not_for_kids = $not_for_kids;

    return $this;
  }

  /**
   * @return Collection<int, ProjectCodeStatistics>
   */
  public function getCodeStatistics(): Collection
  {
    return $this->code_statistics;
  }

  public function getLatestCodeStatistics(): ?ProjectCodeStatistics
  {
    if ($this->code_statistics->isEmpty()) {
      return null;
    }

    return $this->code_statistics->first() ?: null;
  }

  public function hasMissingFiles(): bool
  {
    return $this->has_missing_files;
  }

  public function setHasMissingFiles(bool $has_missing_files): Project
  {
    $this->has_missing_files = $has_missing_files;

    return $this;
  }

  public function getSlug(): ?string
  {
    return $this->slug;
  }

  public function setSlug(?string $slug): Project
  {
    $this->slug = $slug;

    return $this;
  }
}
