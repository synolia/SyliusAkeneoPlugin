<?php

declare(strict_types=1);

namespace Tests\Synolia\SyliusAkeneoPlugin\PHPUnit\Task\Product;

use Akeneo\Pim\ApiClient\AkeneoPimClientInterface;
use Akeneo\Pim\ApiClient\Api\ProductApi;
use Akeneo\Pim\ApiClient\Api\ReferenceEntityAttributeApi;
use Akeneo\Pim\ApiClient\Api\ReferenceEntityAttributeOptionApi;
use Akeneo\Pim\ApiClient\Api\ReferenceEntityRecordApi;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use donatj\MockWebServer\Response;
use PHPUnit\Framework\Attributes\CoversNothing;
use Sylius\Component\Core\Model\ProductInterface;
use Sylius\Component\Core\Model\ProductVariantInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Synolia\SyliusAkeneoPlugin\Factory\CategoryPipelineFactory;
use Synolia\SyliusAkeneoPlugin\Factory\ProductModelPipelineFactory;
use Synolia\SyliusAkeneoPlugin\Factory\ProductPipelineFactory;
use Synolia\SyliusAkeneoPlugin\Payload\Category\CategoryPayload;
use Synolia\SyliusAkeneoPlugin\Payload\Product\ProductPayload;
use Synolia\SyliusAkeneoPlugin\Payload\ProductModel\ProductModelPayload;
use Synolia\SyliusAkeneoPlugin\Provider\Data\AkeneoAttributePropertiesProvider;
use Synolia\SyliusAkeneoPlugin\Provider\TaskProvider;
use Synolia\SyliusAkeneoPlugin\Task\Product\DisableRemovedProductVariantsTask;

/**
 * products_all_with_removed_variants.json is products_all.json without the variant 1111111131 of apollon_yellow
 * and without all the variants (1111111119, 1111111120, 1111111121) of apollon_blue.
 *
 * @internal
 */
#[CoversNothing]
final class DisableRemovedProductVariantsTaskTest extends AbstractTaskTestCase
{
    private const VARIANTS_BY_MODEL = [
        'apollon_yellow' => ['1111111128', '1111111129', '1111111130', '1111111131'],
        'apollon_blue' => ['1111111119', '1111111120', '1111111121'],
    ];

    private AkeneoPimClientInterface $client;

    private bool $hasCommonProduct = false;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var AkeneoAttributePropertiesProvider $akeneoPropertiesProvider */
        $akeneoPropertiesProvider = $this->getContainer()->get(AkeneoAttributePropertiesProvider::class);
        $akeneoPropertiesProvider->setLoadsAllAttributesAtOnce(true);
        $this->client = $this->createClient();

        $this->mockReferenceEntities();
        $this->createProductConfiguration();
        $this->getContainer()->get(CategoryPipelineFactory::class)->create()->process(new CategoryPayload($this->client));
        $this->importAttributes();
        $this->importProductModels();
        $this->importProducts('products_all.json', false);
        $this->restoreVariants();

        foreach (['1111111130', '1111111131', '1111111119', '1111111171'] as $variantCode) {
            $this->assertTrue($this->getVariant($variantCode)->isEnabled());
        }
    }

    protected function tearDown(): void
    {
        $this->restoreVariants();

        parent::tearDown();
    }

    public function testVariantRemovedFromAkeneoIsDisabled(): void
    {
        $this->importProducts('products_all_with_removed_variants.json', true);

        $this->assertFalse($this->getVariant('1111111131')->isEnabled());
        $this->assertSame('apollon_yellow', $this->getVariant('1111111131')->getProduct()?->getCode());

        foreach (['1111111130', '1111111128', '1111111129'] as $variantCode) {
            $this->assertTrue($this->getVariant($variantCode)->isEnabled());
        }

        $this->assertSame(['apollon_blue', 'apollon_yellow'], $this->getLastRequestedParentModels());
    }

    public function testImportProductsCommandOption(): void
    {
        $this->server->setResponseOfPath(
            '/' . ProductApi::PRODUCTS_URI,
            new Response($this->getFileContent('products_all_with_removed_variants.json'), [], HttpResponse::HTTP_OK),
        );

        $commandTester = new CommandTester((new Application(self::$kernel))->find('akeneo:import:products'));
        $commandTester->execute(['--disable-removed-variants' => true]);
        $commandTester->assertCommandIsSuccessful();
        $this->manager->clear();

        $this->assertFalse($this->getVariant('1111111131')->isEnabled());
        $this->assertTrue($this->getVariant('1111111130')->isEnabled());
    }

    public function testVariantRemovedFromAkeneoStaysEnabledWithoutTheOption(): void
    {
        $this->importProducts('products_all_with_removed_variants.json', false);

        $this->assertTrue($this->getVariant('1111111131')->isEnabled());
    }

    public function testVariantsAreKeptWhenNoneOfTheProductVariantsExistsInAkeneo(): void
    {
        $this->importProducts('products_all_with_removed_variants.json', true);

        foreach (['1111111119', '1111111120', '1111111121'] as $variantCode) {
            $this->assertTrue($this->getVariant($variantCode)->isEnabled());
        }
    }

    public function testSimpleProductVariantIsNotChecked(): void
    {
        $this->server->setResponseOfPath(
            '/' . ProductApi::PRODUCTS_URI,
            new Response($this->getFileContent('products_all_with_removed_variants.json'), [], HttpResponse::HTTP_OK),
        );
        $this->runTask();

        // 1111111171 has no parent: its product is not a product model, so it is not checked
        $this->assertTrue($this->getVariant('1111111171')->isEnabled());
        $this->assertNotContains('1111111171', $this->getLastRequestedParentModels());
        $this->assertFalse($this->getVariant('1111111131')->isEnabled());
    }

    public function testVariantsOfCommonModelAreCheckedAgainstItsSubModels(): void
    {
        /** @var ProductInterface $commonProduct */
        $commonProduct = $this->getContainer()->get('sylius.factory.product')->createNew();
        $commonProduct->setCode('apollon');
        $this->manager->persist($commonProduct);
        $this->hasCommonProduct = true;

        foreach (['1111111130', '1111111131', '1111111128', '1111111129'] as $variantCode) {
            $commonProduct->addVariant($this->getVariant($variantCode));
        }
        $this->manager->flush();

        $this->server->setResponseOfPath(
            '/' . ProductApi::PRODUCTS_URI,
            new Response($this->getFileContent('products_all_with_removed_variants.json'), [], HttpResponse::HTTP_OK),
        );

        $this->runTask();

        $this->assertSame('apollon', $this->getVariant('1111111131')->getProduct()?->getCode());
        $this->assertFalse($this->getVariant('1111111131')->isEnabled());
        $this->assertTrue($this->getVariant('1111111130')->isEnabled());
        $this->assertSame(
            ['apollon', 'apollon_blue', 'apollon_green', 'apollon_yellow'],
            $this->getLastRequestedParentModels(),
        );
    }

    public function testNoVariantIsDisabledWhenAkeneoApiFails(): void
    {
        $this->server->setResponseOfPath(
            '/' . ProductApi::PRODUCTS_URI,
            new Response('{"code":500,"message":"Internal error."}', [], HttpResponse::HTTP_INTERNAL_SERVER_ERROR),
        );

        $this->runTask();

        foreach (['1111111130', '1111111131', '1111111119'] as $variantCode) {
            $this->assertTrue($this->getVariant($variantCode)->isEnabled());
        }
    }

    /**
     * The tests share the database: put the variants back on their product, enabled, and remove the common product.
     */
    private function restoreVariants(): void
    {
        $connection = $this->manager->getConnection();

        foreach (self::VARIANTS_BY_MODEL as $model => $variantCodes) {
            $connection->executeStatement(
                'UPDATE sylius_product_variant SET enabled = 1, product_id = (SELECT id FROM sylius_product WHERE code = ?) WHERE code IN (?)',
                [$model, $variantCodes],
                [ParameterType::STRING, ArrayParameterType::STRING],
            );
        }

        $this->manager->clear();

        if ($this->hasCommonProduct) {
            $commonProduct = $this->getContainer()->get('sylius.repository.product')->findOneBy(['code' => 'apollon']);
            $this->assertInstanceOf(ProductInterface::class, $commonProduct);
            $this->assertCount(0, $commonProduct->getVariants());
            $this->manager->remove($commonProduct);
            $this->manager->flush();
            $this->hasCommonProduct = false;
        }
    }

    private function mockReferenceEntities(): void
    {
        $this->server->setResponseOfPath(
            '/' . sprintf(ReferenceEntityAttributeApi::REFERENCE_ENTITY_ATTRIBUTES_URI, 'couleur'),
            new Response($this->getFileContent('entity_couleur_attributes.json'), [], HttpResponse::HTTP_OK),
        );

        $this->server->setResponseOfPath(
            '/' . sprintf(ReferenceEntityAttributeOptionApi::REFERENCE_ENTITY_ATTRIBUTE_OPTIONS_URI, 'couleur', 'filtre_couleur_1'),
            new Response($this->getFileContent('entity_couleur_filtre_couleur_1_options.json'), [], HttpResponse::HTTP_OK),
        );

        $this->server->setResponseOfPath(
            '/' . sprintf(ReferenceEntityRecordApi::REFERENCE_ENTITY_RECORD_URI, 'couleur', 'noir'),
            new Response($this->getFileContent('reference_entity_couleur_record_noir.json'), [], HttpResponse::HTTP_OK),
        );
    }

    private function importProductModels(): void
    {
        $productModelPayload = new ProductModelPayload($this->client);
        $productModelPayload->setProcessAsSoonAsPossible(false);

        $this->getContainer()->get(ProductModelPipelineFactory::class)->create()->process($productModelPayload);
    }

    private function importProducts(string $file, bool $disableRemovedVariants): void
    {
        $this->server->setResponseOfPath(
            '/' . ProductApi::PRODUCTS_URI,
            new Response($this->getFileContent($file), [], HttpResponse::HTTP_OK),
        );

        $productPayload = new ProductPayload($this->client);
        $productPayload->setProcessAsSoonAsPossible(false);
        $productPayload->setDisableRemovedVariants($disableRemovedVariants);

        $this->getContainer()->get(ProductPipelineFactory::class)->create()->process($productPayload);
        $this->manager->clear();
    }

    private function runTask(): void
    {
        $productPayload = new ProductPayload($this->client);
        $productPayload->setDisableRemovedVariants(true);

        /** @var TaskProvider $taskProvider */
        $taskProvider = $this->getContainer()->get(TaskProvider::class);
        $taskProvider->get(DisableRemovedProductVariantsTask::class)->__invoke($productPayload);
        $this->manager->clear();
    }

    private function getVariant(string $code): ProductVariantInterface
    {
        $productVariant = $this->getContainer()->get('sylius.repository.product_variant')->findOneBy(['code' => $code]);
        $this->assertInstanceOf(ProductVariantInterface::class, $productVariant);

        return $productVariant;
    }

    /**
     * @return string[]
     */
    private function getLastRequestedParentModels(): array
    {
        $request = $this->server->getLastRequest();
        $this->assertNotNull($request);
        $this->assertSame('/' . ProductApi::PRODUCTS_URI, $request->getParsedUri()['path']);

        parse_str($request->getParsedUri()['query'] ?? '', $query);
        $this->assertIsString($query['search']);
        $search = json_decode($query['search'], true);
        $this->assertSame('IN', $search['parent'][0]['operator']);

        $models = $search['parent'][0]['value'];
        sort($models);

        return $models;
    }
}
