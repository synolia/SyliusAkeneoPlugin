<?php

declare(strict_types=1);

namespace Synolia\SyliusAkeneoPlugin\Task\Product;

use Akeneo\Pim\ApiClient\AkeneoPimClientInterface;
use Akeneo\Pim\ApiClient\Search\Operator;
use Akeneo\Pim\ApiClient\Search\SearchBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\ProductVariantInterface;
use Sylius\Component\Resource\Repository\RepositoryInterface;
use Synolia\SyliusAkeneoPlugin\Payload\PipelinePayloadInterface;
use Synolia\SyliusAkeneoPlugin\Payload\Product\ProductPayload;
use Synolia\SyliusAkeneoPlugin\Provider\Configuration\Api\ApiConnectionProviderInterface;
use Synolia\SyliusAkeneoPlugin\Repository\ProductGroupRepository;
use Synolia\SyliusAkeneoPlugin\Task\AkeneoTaskInterface;
use Throwable;

/**
 * Disables the enabled variants of the products imported from Akeneo product models
 * when their variant product no longer exists under these product models in Akeneo.
 *
 * Variants are disabled rather than deleted, as a variant which has been ordered cannot be deleted.
 */
final class DisableRemovedProductVariantsTask implements AkeneoTaskInterface
{
    private const PRODUCTS_PER_REQUEST = 50;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private RepositoryInterface $productVariantRepository,
        private ProductGroupRepository $productGroupRepository,
        private ApiConnectionProviderInterface $apiConnectionProvider,
        private LoggerInterface $akeneoLogger,
    ) {
    }

    public function __invoke(PipelinePayloadInterface $payload): PipelinePayloadInterface
    {
        if (!$payload instanceof ProductPayload || !$payload->isDisableRemovedVariants()) {
            return $payload;
        }

        $this->akeneoLogger->debug(self::class);

        $childModelsByModel = $this->getChildModelsByModel();

        foreach (array_chunk($this->getProductCodes(), self::PRODUCTS_PER_REQUEST) as $productCodes) {
            $this->disableRemovedVariants($payload->getAkeneoPimClient(), $productCodes, $childModelsByModel);
        }

        return $payload;
    }

    /**
     * @param string[] $productCodes
     * @param array<string, string[]> $childModelsByModel
     */
    private function disableRemovedVariants(
        AkeneoPimClientInterface $client,
        array $productCodes,
        array $childModelsByModel,
    ): void {
        $models = $productCodes;
        foreach ($productCodes as $productCode) {
            $models = [...$models, ...$childModelsByModel[$productCode] ?? []];
        }

        try {
            $akeneoVariantCodes = $this->getAkeneoVariantCodes($client, $models);
        } catch (Throwable $throwable) {
            $this->akeneoLogger->error('Unable to retrieve the variant products of the product models, no variant disabled.', [
                'product_models' => $models,
                'exception' => $throwable,
            ]);

            return;
        }

        foreach ($this->getEnabledVariantCodesByProduct($productCodes) as $productCode => $variantCodes) {
            $removedVariantCodes = array_values(array_filter(
                $variantCodes,
                static fn (string $variantCode): bool => !isset($akeneoVariantCodes[$variantCode]),
            ));

            if (\count($removedVariantCodes) === \count($variantCodes)) {
                $this->akeneoLogger->warning(sprintf(
                    'Skipped disabling the variants of product "%s" as none of them exists in Akeneo anymore.',
                    $productCode,
                ));

                continue;
            }

            $this->disableVariants($productCode, $removedVariantCodes);
        }

        $this->entityManager->flush();
    }

    /**
     * @param string[] $variantCodes
     */
    private function disableVariants(string $productCode, array $variantCodes): void
    {
        foreach ($variantCodes as $variantCode) {
            $productVariant = $this->productVariantRepository->findOneBy(['code' => $variantCode]);

            if (!$productVariant instanceof ProductVariantInterface) {
                continue;
            }

            $productVariant->setEnabled(false);

            $this->akeneoLogger->info(sprintf(
                'Disabled variant "%s" of product "%s" as it no longer exists in Akeneo.',
                $variantCode,
                $productCode,
            ));
        }
    }

    /**
     * @param string[] $models
     *
     * @return array<string, true>
     */
    private function getAkeneoVariantCodes(AkeneoPimClientInterface $client, array $models): array
    {
        $searchBuilder = new SearchBuilder();
        $searchBuilder->addFilter('parent', Operator::IN, array_values(array_unique($models)));

        $variantCodes = [];
        $resources = $client->getProductApi()->all(
            $this->apiConnectionProvider->get()->getPaginationSize(),
            ['search' => $searchBuilder->getFilters()],
        );

        /** @var array{identifier: string} $resource */
        foreach ($resources as $resource) {
            $variantCodes[$resource['identifier']] = true;
        }

        return $variantCodes;
    }

    /**
     * Product models are imported as the products holding their variants.
     *
     * @return string[]
     */
    private function getProductCodes(): array
    {
        /** @var array<array{code: string}> $results */
        $results = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT product.code')
            ->from($this->productVariantRepository->getClassName(), 'variant')
            ->join('variant.product', 'product')
            ->join($this->productGroupRepository->getClassName(), 'productGroup', 'WITH', 'productGroup.model = product.code')
            ->where('variant.enabled = true')
            ->orderBy('product.code')
            ->getQuery()
            ->getScalarResult()
        ;

        return array_column($results, 'code');
    }

    /**
     * When the common model is imported as the product, its variants belong to its sub product models in Akeneo.
     *
     * @return array<string, string[]>
     */
    private function getChildModelsByModel(): array
    {
        /** @var array<array{parentModel: string, model: string}> $results */
        $results = $this->productGroupRepository->createQueryBuilder('productGroup')
            ->select('parent.model AS parentModel', 'productGroup.model AS model')
            ->join('productGroup.parent', 'parent')
            ->getQuery()
            ->getScalarResult()
        ;

        $childModelsByModel = [];
        foreach ($results as $result) {
            $childModelsByModel[$result['parentModel']][] = $result['model'];
        }

        return $childModelsByModel;
    }

    /**
     * @param string[] $productCodes
     *
     * @return array<string, string[]>
     */
    private function getEnabledVariantCodesByProduct(array $productCodes): array
    {
        /** @var array<array{productCode: string, variantCode: string}> $results */
        $results = $this->entityManager->createQueryBuilder()
            ->select('product.code AS productCode', 'variant.code AS variantCode')
            ->from($this->productVariantRepository->getClassName(), 'variant')
            ->join('variant.product', 'product')
            ->where('variant.enabled = true')
            ->andWhere('product.code IN (:productCodes)')
            ->setParameter('productCodes', $productCodes)
            ->getQuery()
            ->getScalarResult()
        ;

        $variantCodesByProduct = [];
        foreach ($results as $result) {
            $variantCodesByProduct[$result['productCode']][] = $result['variantCode'];
        }

        return $variantCodesByProduct;
    }
}
