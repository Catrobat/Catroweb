<?php

declare(strict_types=1);

namespace App\DB\Entity;

use App\DB\Entity\Project\Project;
use App\DB\Entity\Studio\Studio;
use App\DB\EntityRepository\FeaturedBannerRepository;
use App\DB\Generator\MyUuidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\HttpFoundation\File\File;

#[ORM\Table(name: 'featured_banner')]
#[ORM\Entity(repositoryClass: FeaturedBannerRepository::class)]
class FeaturedBanner
{
  public ?File $file = null;

  public ?string $old_image_type = null;

  public ?string $removed_id = null;

  public function __construct()
  {
    $this->created_on = new \DateTime();
  }

  #[ORM\Id]
  #[ORM\Column(type: Types::GUID)]
  #[ORM\GeneratedValue(strategy: 'CUSTOM')]
  #[ORM\CustomIdGenerator(class: MyUuidGenerator::class)]
  protected ?string $id = null;

  #[ORM\Column(type: Types::STRING, length: 20)]
  protected string $type = 'project';

  #[ORM\ManyToOne(targetEntity: Project::class, fetch: 'EAGER')]
  #[ORM\JoinColumn(name: 'program_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
  protected ?Project $project = null;

  #[ORM\ManyToOne(targetEntity: Studio::class, fetch: 'EAGER')]
  #[ORM\JoinColumn(name: 'studio_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
  protected ?Studio $studio = null;

  #[ORM\Column(type: Types::STRING, nullable: true)]
  protected ?string $url = null;

  #[ORM\Column(type: Types::STRING, nullable: true)]
  protected ?string $video_url = null;

  /**
   * @var string[]|null flavor names this banner is visible on; null = all flavors
   */
  #[ORM\Column(type: Types::JSON, nullable: true)]
  protected ?array $flavors = null;

  /**
   * @var string[]|null locales (`de`, `de_AT`) this banner is shown for; null = everyone
   */
  #[ORM\Column(type: Types::JSON, nullable: true)]
  protected ?array $locales = null;

  #[ORM\Column(type: Types::STRING)]
  protected string $image_type = '';

  #[ORM\Column(type: Types::STRING, nullable: true)]
  protected ?string $title = null;

  #[ORM\Column(type: Types::BOOLEAN)]
  protected bool $active = true;

  #[ORM\Column(type: Types::INTEGER)]
  protected int $priority = 0;

  #[ORM\Column(type: Types::DATETIME_MUTABLE)]
  protected \DateTime $created_on;

  #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
  protected ?\DateTime $updated_on = null;

  public function getId(): ?string
  {
    return $this->id;
  }

  public function getType(): string
  {
    return $this->type;
  }

  public function setType(string $type): self
  {
    $this->type = $type;

    return $this;
  }

  public function getProject(): ?Project
  {
    return $this->project;
  }

  public function setProject(?Project $project): self
  {
    $this->project = $project;

    return $this;
  }

  public function getStudio(): ?Studio
  {
    return $this->studio;
  }

  public function setStudio(?Studio $studio): self
  {
    $this->studio = $studio;

    return $this;
  }

  public function getUrl(): ?string
  {
    return $this->url;
  }

  public function setUrl(?string $url): self
  {
    $this->url = $url;

    return $this;
  }

  public function getVideoUrl(): ?string
  {
    return $this->video_url;
  }

  public function setVideoUrl(?string $video_url): self
  {
    $this->video_url = $video_url;

    return $this;
  }

  /**
   * @return string[]|null
   */
  public function getFlavors(): ?array
  {
    return $this->flavors;
  }

  /**
   * @param string[]|null $flavors
   */
  public function setFlavors(?array $flavors): self
  {
    $this->flavors = (null !== $flavors && [] !== $flavors) ? array_values($flavors) : null;

    return $this;
  }

  /**
   * @return string[]|null
   */
  public function getLocales(): ?array
  {
    return $this->locales;
  }

  /**
   * @param string[]|null $locales
   */
  public function setLocales(?array $locales): self
  {
    $normalized = array_values(array_unique(array_filter(array_map(self::normalizeLocale(...), $locales ?? []))));
    $this->locales = [] !== $normalized ? $normalized : null;

    return $this;
  }

  /**
   * `de-at`, `DE_AT`, `de-AT,de;q=0.9` → `de_AT`; `DE` → `de`; other subtags fall
   * back to the language (`sr_Latn`, `es-419`, `zh-Hant-TW` → `sr`, `es`, `zh`);
   * anything else → null.
   */
  public static function normalizeLocale(string $locale): ?string
  {
    $tag = trim(explode(';', explode(',', $locale)[0])[0]);
    if (1 !== preg_match('/^([a-z]{2,3})((?:[-_][a-z0-9]+)*)$/i', $tag, $m)) {
      return null;
    }

    $region = explode('_', str_replace('-', '_', $m[2]))[1] ?? '';

    return strtolower($m[1]).(1 === preg_match('/^[a-z]{2}$/i', $region) ? '_'.strtoupper($region) : '');
  }

  public function getImageType(): string
  {
    return $this->image_type;
  }

  public function setImageType(string $image_type): self
  {
    $this->image_type = $image_type;

    return $this;
  }

  public function getTitle(): ?string
  {
    return $this->title;
  }

  public function setTitle(?string $title): self
  {
    $this->title = $title;

    return $this;
  }

  public function getActive(): bool
  {
    return $this->active;
  }

  public function setActive(bool $active): self
  {
    $this->active = $active;

    return $this;
  }

  public function getPriority(): int
  {
    return $this->priority;
  }

  public function setPriority(int $priority): self
  {
    $this->priority = $priority;

    return $this;
  }

  public function getCreatedOn(): \DateTime
  {
    return $this->created_on;
  }

  public function setCreatedOn(\DateTime $created_on): self
  {
    $this->created_on = $created_on;

    return $this;
  }

  public function getUpdatedOn(): ?\DateTime
  {
    return $this->updated_on;
  }

  public function setUpdatedOn(?\DateTime $updated_on): self
  {
    $this->updated_on = $updated_on;

    return $this;
  }

  public function setNewFeaturedImage(File $file): void
  {
    $this->file = $file;
  }
}
