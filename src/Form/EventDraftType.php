<?php

declare(strict_types=1);

namespace App\Form;

use App\Backoffice\EventDraft;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** @extends AbstractType<EventDraft> */
final class EventDraftType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, ['label' => 'Nom', 'empty_data' => ''])
            ->add('venue', TextType::class, ['label' => 'Salle', 'empty_data' => ''])
            ->add('city', TextType::class, ['label' => 'Ville', 'empty_data' => ''])
            ->add('startsAt', DateTimeType::class, [
                'label' => 'Date et heure (heure de Paris)',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'model_timezone' => 'UTC',
                'view_timezone' => 'Europe/Paris',
            ])
            ->add('description', TextareaType::class, ['label' => 'Description', 'required' => false, 'empty_data' => '', 'attr' => ['rows' => 4]])
            ->add('waitingRoom', CheckboxType::class, [
                'label' => 'Salle d\'attente virtuelle',
                'help' => 'Pour une vente qui attire plus d\'acheteurs que de places : les visiteurs entrent dans l\'ordre d\'arrivée, sans surcharger le site.',
                'required' => false,
            ])
            ->add('categories', CollectionType::class, [
                'entry_type' => CategoryDraftType::class,
                'allow_add' => true,
                'prototype' => true,
                'by_reference' => false,
                'label' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => EventDraft::class]);
    }
}
