<?php

declare(strict_types=1);

namespace App\Form\User;

use App\Entity\User\Group;
use Override;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

use function Symfony\Component\Translation\t;

/**
 * The name of a custom SCIM group: what the sync pushes under and what the source correlates
 * groups by. The membership is managed on the group's own page, not here.
 *
 * @extends AbstractType<Group>
 */
class ScimCustomGroupType extends AbstractType
{
    /**
     * @param array<string, mixed> $options
     */
    #[Override]
    public function buildForm(
        FormBuilderInterface $builder,
        array $options,
    ): void {
        $builder->add(
            'displayName',
            TextType::class,
            [
                'label' => t('Name'),
                'constraints' => [new Assert\NotBlank()],
            ],
        );
    }

    #[Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Group::class,
        ]);
    }
}
