<?php

declare(strict_types=1);

namespace App\Admin;

use App\Admin\Projects\ProjectsAdmin;
use App\Admin\Studios\StudioAdmin;
use App\DB\Entity\FeaturedBanner;
use App\DB\Entity\Flavor;
use App\DB\Entity\Project\Project;
use App\Storage\ImageRepository;
use App\Storage\Images\RasterImage;
use Sonata\AdminBundle\Admin\AbstractAdmin;
use Sonata\AdminBundle\Datagrid\DatagridMapper;
use Sonata\AdminBundle\Datagrid\ListMapper;
use Sonata\AdminBundle\Form\FormMapper;
use Sonata\AdminBundle\Form\Type\ModelAutocompleteType;
use Sonata\AdminBundle\Object\Metadata;
use Sonata\AdminBundle\Object\MetadataInterface;
use Sonata\AdminBundle\Route\RouteCollectionInterface;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Validator\Constraints\Image;

/**
 * @phpstan-extends AbstractAdmin<FeaturedBanner>
 */
class FeaturedBannerAdmin extends AbstractAdmin
{
  #[\Override]
  protected function generateBaseRouteName(bool $isChildAdmin = false): string
  {
    return 'admin_featured_banner';
  }

  #[\Override]
  protected function generateBaseRoutePattern(bool $isChildAdmin = false): string
  {
    return 'featured/banner';
  }

  public function __construct(
    private readonly ImageRepository $featured_image_repository,
  ) {
  }

  public function getFeaturedImageUrl(FeaturedBanner $object): string
  {
    $id = $object->getId();
    if (null === $id) {
      return '';
    }

    $image_type = $object->getImageType();
    if ('' === $image_type) {
      return '/images/default/screenshot-card@1x.webp';
    }

    return '/'.$this->featured_image_repository->getWebPath($id, $image_type, true);
  }

  #[\Override]
  public function getObjectMetadata($object): MetadataInterface
  {
    /** @var FeaturedBanner $banner */
    $banner = $object;

    return new Metadata(
      $banner->getTitle() ?? 'Banner #'.$banner->getId(),
      $banner->getType(),
      $this->getFeaturedImageUrl($banner),
    );
  }

  #[\Override]
  protected function preUpdate(object $object): void
  {
    /** @var FeaturedBanner $banner */
    $banner = $object;

    $banner->old_image_type = $banner->getImageType();
    $banner->setUpdatedOn(new \DateTime());
  }

  #[\Override]
  protected function configureFormFields(FormMapper $form): void
  {
    /** @var FeaturedBanner $banner */
    $banner = $this->getSubject();
    $isNew = null === $banner->getId();

    $file_options = [
      'required' => $isNew,
      // ImageRepository::save() reads only these (RasterImage): anything else is a field error, not an error page.
      'constraints' => [new Image(mimeTypes: RasterImage::MIME_TYPES, maxPixels: RasterImage::MAX_PIXELS)],
    ];

    $ratioHint = 'Recommended: 3:1 ratio (e.g. 1200×400 or 1800×600). Images will be cropped to fit.';
    if (!$isNew) {
      $imageUrl = $this->getFeaturedImageUrl($banner);
      $file_options['help'] = '' !== $imageUrl
        ? '<img src="'.$imageUrl.'" width="300" style="border-radius:6px;margin-bottom:4px;display:block;">'.$ratioHint
        : 'No image uploaded. '.$ratioHint;
    } else {
      $file_options['help'] = $ratioHint;
    }

    $form
      ->add('type', ChoiceType::class, [
        'choices' => [
          'Project' => 'project',
          'Studio' => 'studio',
          'Link' => 'link',
          'Image' => 'image',
          'Video' => 'video',
        ],
        'required' => true,
      ])
      ->add('project', ModelAutocompleteType::class, [
        'property' => 'name',
        'to_string_callback' => static fn (Project $project): string => (string) $project, // with the id: names repeat
        'minimum_input_length' => 1,
        'target_admin_access_action' => ProjectsAdmin::AUTOCOMPLETE,
        'btn_add' => false,
        'strict' => true,
        'required' => false,
        'help' => 'Search a project by name (for type "project")',
      ])
      ->add('studio', ModelAutocompleteType::class, [
        'property' => 'name',
        'minimum_input_length' => 1,
        'target_admin_access_action' => StudioAdmin::AUTOCOMPLETE,
        'btn_add' => false,
        'strict' => true,
        'required' => false,
        'help' => 'Search a studio by name (for type "studio")',
      ])
      ->add('url', UrlType::class, [
        'required' => false,
        'help' => 'Custom URL (for type "link")',
      ])
      ->add('video_url', UrlType::class, [
        'required' => false,
        'help' => 'YouTube embed URL (for type "video"), e.g. https://www.youtube.com/embed/VIDEO_ID',
      ])
      ->add('file', FileType::class, $file_options)
      ->add('flavors', ChoiceType::class, [
        'choices' => array_combine(
          array_map('ucfirst', Flavor::ALL),
          Flavor::ALL,
        ),
        'multiple' => true,
        'expanded' => true,
        'required' => false,
        'help' => 'Select flavors to show this banner on. Leave empty for all flavors.',
      ])
      ->add('locales', TextType::class, [
        'required' => false,
        'help' => 'Comma-separated languages or locales to show this banner for, e.g. "de, fr_CA". "de" also covers "de_AT". Leave empty for everyone.',
        'invalid_message' => 'Use language codes like "de" or locales like "de_AT", separated by commas.',
      ])
      ->add('title', TextType::class, [
        'required' => false,
        'help' => 'Optional overlay title for the banner',
      ])
      ->add('priority', IntegerType::class, ['required' => false, 'empty_data' => '0'])
      ->add('active', CheckboxType::class, ['required' => false])
    ;

    $form->getFormBuilder()->get('locales')->addModelTransformer(new CallbackTransformer(
      static fn (?array $locales): string => implode(', ', $locales ?? []),
      static function (?string $input): array {
        $locales = [];
        foreach (array_filter(array_map(trim(...), explode(',', (string) $input))) as $entry) {
          $locales[] = FeaturedBanner::normalizeLocale($entry) ?? throw new TransformationFailedException(sprintf('Invalid locale "%s"', $entry));
        }

        return $locales;
      },
    ));
  }

  #[\Override]
  protected function configureDatagridFilters(DatagridMapper $filter): void
  {
    $filter
      ->add('type')
      ->add('active')
      ->add('priority')
    ;
  }

  #[\Override]
  protected function configureListFields(ListMapper $list): void
  {
    unset($this->getListModes()['mosaic']);
    $list
      ->addIdentifier('id', null, [
        'sortable' => false,
      ])
      ->add('type', 'string', [
        'label' => 'Type',
        'sortable' => true,
      ])
      ->add('Featured Image', null, [
        'accessor' => $this->getFeaturedImageUrl(...),
        'template' => 'Admin/Projects/FeaturedImage.html.twig',
      ])
      ->add('title', 'string')
      ->add('priority', 'integer')
      ->add('active')
      ->add(ListMapper::NAME_ACTIONS, null, [
        'actions' => [
          'edit' => [],
          'delete' => [],
        ],
      ])
    ;
  }

  #[\Override]
  protected function configureRoutes(RouteCollectionInterface $collection): void
  {
    $collection->remove('acl');
  }
}
