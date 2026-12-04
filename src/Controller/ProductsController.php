<?php

declare(strict_types=1);

namespace Synolia\SyliusAkeneoPlugin\Controller;

use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\EntityManagerInterface;
use Sylius\Component\Resource\Repository\RepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Contracts\Translation\TranslatorInterface;
use Synolia\SyliusAkeneoPlugin\Entity\ProductConfiguration;
use Synolia\SyliusAkeneoPlugin\Form\Type\ProductConfigurationType;

#[AsController]
final class ProductsController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RepositoryInterface $productConfigurationRepository,
        private TranslatorInterface $translator,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        /** @var ProductConfiguration $productConfiguration */
        $productConfiguration = $this->productConfigurationRepository->findOneBy([], ['id' => 'DESC']) ?? new ProductConfiguration();

        $form = $this->createForm(ProductConfigurationType::class, $productConfiguration);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var ProductConfiguration $productConfigurationData */
            $productConfigurationData = $form->getData();

            $this->removeElements($productConfiguration->getAkeneoImageAttributes(), $productConfigurationData->getAkeneoImageAttributes());
            $this->removeElements($productConfiguration->getProductImagesMapping(), $productConfigurationData->getProductImagesMapping());

            $this->entityManager->persist($form->getData());
            $this->entityManager->flush();

            $request->getSession()->getFlashBag()->add('success', $this->translator->trans('akeneo.ui.admin.changes_successfully_saved'));
        }

        return $this->render(
            '@SynoliaSyliusAkeneoPlugin/admin/layout.html.twig',
            [
                'hook_suffix' => 'akeneo.products_configuration',
                'form' => $form,
            ],
        );
    }

    private function removeElements(?Collection $productConfiguration, ?Collection $productConfigurationData): void
    {
        if (!$productConfiguration instanceof \Doctrine\Common\Collections\Collection || !$productConfigurationData instanceof \Doctrine\Common\Collections\Collection) {
            return;
        }

        foreach ($productConfiguration as $defaultTax) {
            if (!in_array($defaultTax, $productConfigurationData->toArray(), true)) {
                $this->entityManager->remove($defaultTax);
            }
        }
    }
}
