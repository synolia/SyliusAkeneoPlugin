<?php

declare(strict_types=1);

namespace Synolia\SyliusAkeneoPlugin\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Contracts\Translation\TranslatorInterface;
use Synolia\SyliusAkeneoPlugin\Entity\CategoryConfiguration;
use Synolia\SyliusAkeneoPlugin\Form\Type\CategoriesConfigurationType;
use Synolia\SyliusAkeneoPlugin\Repository\CategoryConfigurationRepository;

#[AsController]
final class CategoriesController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CategoryConfigurationRepository $categoriesConfigurationRepository,
        private TranslatorInterface $translator,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $categoriesConfigurations = $this->categoriesConfigurationRepository->getCategoriesConfiguration();
        if (!$categoriesConfigurations instanceof CategoryConfiguration) {
            $categoriesConfigurations = new CategoryConfiguration();
        }

        $form = $this->createForm(CategoriesConfigurationType::class, $categoriesConfigurations);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->persist($form->getData());
            $this->entityManager->flush();

            $request->getSession()->getFlashBag()->add('success', $this->translator->trans('akeneo.ui.admin.changes_successfully_saved'));
        }

        return $this->render(
            '@SynoliaSyliusAkeneoPlugin/admin/layout.html.twig',
            [
                'hook_suffix' => 'akeneo.categories',
                'form' => $form,
            ],
        );
    }
}
