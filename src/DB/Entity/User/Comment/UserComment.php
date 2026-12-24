<?php

declare(strict_types=1);

namespace App\DB\Entity\User\Comment;

use App\DB\Entity\Project\Project;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioActivity;
use App\DB\Entity\User\Notifications\CommentNotification;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\User\Comment\UserCommentRepository;
use App\DB\Generator\MyUuidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Table(name: 'user_comment')]
#[ORM\Index(name: 'parent_id_idx', columns: ['parent_id'])]
#[ORM\Index(name: 'user_id_idx', columns: ['user_id'])]
#[ORM\Index(name: 'program_id_idx', columns: ['programId'])]
#[ORM\Index(name: 'studio_idx', columns: ['studio'])]
#[ORM\Index(name: 'upload_date_idx', columns: ['uploadDate'])]
#[ORM\Index(name: 'idx_comment_project_date', columns: ['programId', 'uploadDate'])]
#[ORM\Index(name: 'idx_comment_parent_date', columns: ['parent_id', 'uploadDate'])]
#[ORM\Index(name: 'idx_comment_doc_date', columns: ['doc_path', 'uploadDate'])]
#[ORM\Entity(repositoryClass: UserCommentRepository::class)]
class UserComment implements \Stringable
{
  /** Longest message of a new comment (mirrors maxLength of the comment requests in the API spec). */
  public const int MAX_TEXT_LENGTH = 5000;

  #[ORM\Id]
  #[ORM\GeneratedValue(strategy: 'CUSTOM')]
  #[ORM\CustomIdGenerator(class: MyUuidGenerator::class)]
  #[ORM\Column(type: Types::GUID)]
  protected ?string $id = null;

  /**
   * The User who wrote this UserComment. If this User gets deleted, this UserComment gets deleted as well.
   */
  #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: true)]
  #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'comments')]
  protected ?User $user = null;

  /**
   * The CommentNotification triggered by creating this UserComment.
   * If this UserComment gets deleted, this CommentNotification gets deleted as well.
   */
  #[ORM\OneToOne(targetEntity: CommentNotification::class, mappedBy: 'comment', cascade: ['remove'])]
  protected ?CommentNotification $notification = null;

  #[ORM\Column(type: Types::DATETIME_MUTABLE)]
  protected ?\DateTime $uploadDate = null;

  #[ORM\Column(type: Types::TEXT)]
  protected ?string $text = null;

  #[ORM\Column(type: Types::STRING)]
  protected ?string $username = null;

  /**
   * The Program which this UserComment comments. If this Program gets deleted, this UserComment gets deleted as well.
   */
  #[ORM\JoinColumn(name: 'programId', referencedColumnName: 'id', nullable: true)]
  #[ORM\ManyToOne(targetEntity: Project::class, inversedBy: 'comments')]
  private ?Project $project = null;

  #[ORM\Column(type: Types::GUID, nullable: true)]
  protected ?string $parent_id = null;

  #[ORM\JoinColumn(name: 'studio', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
  #[ORM\ManyToOne(targetEntity: Studio::class, cascade: ['persist'], inversedBy: 'user_comments')]
  protected ?Studio $studio = null;

  /**
   * The docs page this comments on (DocPage path, `tutorials/jump`). A path, not a DocPage row: the rows are a cache
   * per locale that every sync may replace, and a comment belongs to the page in all of its languages.
   */
  #[ORM\Column(type: Types::STRING, length: 191, nullable: true)]
  protected ?string $doc_path = null;

  #[ORM\Column(type: Types::BOOLEAN, nullable: false, options: ['default' => false])]
  protected bool $is_deleted = false;

  #[ORM\Column(type: Types::BOOLEAN, nullable: false, options: ['default' => false])]
  protected bool $auto_hidden = false;

  /** Since when auto_hidden is set; catro:moderation:purge-hidden deletes moderated content 14 days after it. */
  #[ORM\Column(name: 'auto_hidden_at', type: Types::DATETIME_MUTABLE, nullable: true)]
  protected ?\DateTime $auto_hidden_at = null;

  #[ORM\JoinColumn(name: 'activity', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
  #[ORM\OneToOne(targetEntity: StudioActivity::class, cascade: ['persist'])]
  protected ?StudioActivity $activity = null;

  /**
   * Only on demand, not in database. (currently).
   */
  public ?int $number_of_replies = null;

  #[\Override]
  public function __toString(): string
  {
    return $this->text ?? '';
  }

  /**
   * Returns the Program which this UserComment comments.
   */
  public function getProject(): ?Project
  {
    return $this->project;
  }

  /**
   * Sets the Program which this UserComment comments.
   */
  public function setProject(Project $project): UserComment
  {
    $this->project = $project;

    return $this;
  }

  public function getId(): ?string
  {
    return $this->id;
  }

  public function setId(string $id): UserComment
  {
    $this->id = $id;

    return $this;
  }

  /**
   * Returns the User who wrote this UserComment.
   */
  public function getUser(): ?User
  {
    return $this->user;
  }

  /**
   * Sets the User who wrote this UserComment.
   */
  public function setUser(User $user): UserComment
  {
    $this->user = $user;

    return $this;
  }

  public function getUploadDate(): ?\DateTime
  {
    return $this->uploadDate;
  }

  public function setUploadDate(\DateTime $uploadDate): UserComment
  {
    $this->uploadDate = $uploadDate;

    return $this;
  }

  public function getText(): ?string
  {
    return $this->text;
  }

  public function setText(string $text): UserComment
  {
    $this->text = $text;

    return $this;
  }

  /**
   * The author's current name: the column keeps the name from when the comment was posted.
   */
  public function getUsername(): ?string
  {
    return $this->user?->getUsername() ?? $this->username;
  }

  public function setUsername(string $username): UserComment
  {
    $this->username = $username;

    return $this;
  }

  /**
   * Returns the CommentNotification triggered by creating this UserComment.
   */
  public function getNotification(): ?CommentNotification
  {
    return $this->notification;
  }

  /**
   * Sets the CommentNotification triggered by creating this UserComment.
   */
  public function setNotification(CommentNotification $notification): UserComment
  {
    $this->notification = $notification;

    return $this;
  }

  public function getStudio(): ?Studio
  {
    return $this->studio;
  }

  public function setStudio(?Studio $studio): UserComment
  {
    $this->studio = $studio;

    return $this;
  }

  public function getDocPath(): ?string
  {
    return $this->doc_path;
  }

  public function setDocPath(?string $doc_path): UserComment
  {
    $this->doc_path = $doc_path;

    return $this;
  }

  public function getActivity(): ?StudioActivity
  {
    return $this->activity;
  }

  public function setActivity(?StudioActivity $activity): UserComment
  {
    $this->activity = $activity;

    return $this;
  }

  public function getParentId(): ?string
  {
    return $this->parent_id;
  }

  public function setParentId(?string $parent_id): UserComment
  {
    $this->parent_id = $parent_id;

    return $this;
  }

  public function getIsDeleted(): bool
  {
    return $this->is_deleted;
  }

  public function setIsDeleted(bool $is_deleted): UserComment
  {
    $this->is_deleted = $is_deleted;

    return $this;
  }

  public function getAutoHidden(): bool
  {
    return $this->auto_hidden;
  }

  public function setAutoHidden(bool $auto_hidden): UserComment
  {
    if ($auto_hidden !== $this->auto_hidden) {
      $this->auto_hidden_at = $auto_hidden ? new \DateTime() : null;
    }

    $this->auto_hidden = $auto_hidden;

    return $this;
  }

  public function getNumberOfReplies(): ?int
  {
    return $this->number_of_replies;
  }

  /**
   * @return $this
   */
  public function setNumberOfReplies(?int $number_of_replies): self
  {
    $this->number_of_replies = $number_of_replies;

    return $this;
  }
}
