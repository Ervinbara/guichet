<?php

declare(strict_types=1);

namespace App\Form;

use App\Backoffice\CategoryDraft;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** @extends AbstractType<CategoryDraft> */
final class CategoryDraftType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('id', HiddenType::class)
            ->add('name', TextType::class, ['label' => 'Catégorie', 'empty_data' => ''])
            ->add('priceCents', MoneyType::class, ['label' => 'Prix (€)', 'currency' => false, 'divisor' => 100, 'input' => 'integer', 'html5' => true])
            ->add('quota', IntegerType::class, ['label' => 'Places', 'attr' => ['min' => 0]]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => CategoryDraft::class]);
    }
}
