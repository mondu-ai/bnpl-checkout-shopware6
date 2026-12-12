<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Tests\CodeReviewFixes;

use Mondu\MonduPayment\Components\Invoice\InvoiceDataEntity;
use Mondu\MonduPayment\Components\MonduApi\Service\MonduClient;
use Mondu\MonduPayment\Components\Order\Controller\CreditNoteController;
use Mondu\MonduPayment\Components\Order\Subscriber\CreditNoteSubscriber;
use Mondu\MonduPayment\Components\PluginConfig\Service\ConfigService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Document\DocumentDefinition;
use Shopware\Core\Checkout\Document\DocumentEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Two credit note documents for the same credit items (e.g. a PDF and a ZUGFeRD one on
 * Shopware 6.6) stand for one Mondu credit note: the second document is linked to it,
 * and both are closed together.
 */
class CreditNoteSharedDocumentsTest extends TestCase
{
    private const ORDER = 'order-1';
    // Hex ids: the delete subscriber reads a document id as bin2hex() of the primary key.
    private const INVOICE_DOC = '11111111111111111111111111111111';
    private const FIRST_DOC = '22222222222222222222222222222222';
    private const SECOND_DOC = '33333333333333333333333333333333';

    public function testSecondDocumentForTheSameCreditItemsIsLinkedInsteadOfSent(): void
    {
        $rows = [
            $this->row(self::INVOICE_DOC, 'invoice-uuid', null),
            $this->row(self::FIRST_DOC, 'credit-note-uuid', self::INVOICE_DOC, '2026-01-02 10:00:00'),
        ];
        $invoiceData = $this->invoiceDataRepository($rows);

        $monduClient = $this->createMock(MonduClient::class);
        $monduClient->expects(static::never())->method('createCreditNote');

        $invoiceData->expects(static::once())->method('upsert')->with(static::callback(
            static fn (array $data): bool => $data[0][InvoiceDataEntity::FIELD_DOCUMENT_ID] === self::SECOND_DOC
                && $data[0][InvoiceDataEntity::FIELD_EXTERNAL_INVOICE_UUID] === 'credit-note-uuid'
                && $data[0][InvoiceDataEntity::FIELD_INVOICE_NUMBER] === 'CN-2'
        ));

        // The only credit item is older than the first credit note.
        $subscriber = $this->subscriber($invoiceData, $monduClient, $this->orderWithCreditItem('2026-01-02 09:00:00'));
        $subscriber->onDocumentWritten($this->documentWritten(self::SECOND_DOC, 'CN-2'));
    }

    public function testNewCreditItemIsStillSentAsItsOwnCreditNote(): void
    {
        $rows = [
            $this->row(self::INVOICE_DOC, 'invoice-uuid', null),
            $this->row(self::FIRST_DOC, 'credit-note-uuid', self::INVOICE_DOC, '2026-01-02 10:00:00'),
        ];
        $invoiceData = $this->invoiceDataRepository($rows);

        $monduClient = $this->createMock(MonduClient::class);
        $monduClient->method('setSalesChannelId')->willReturnSelf();
        $monduClient->expects(static::once())->method('createCreditNote')
            ->with('invoice-uuid', static::callback(static fn (array $body): bool => $body['gross_amount_cents'] === 500))
            ->willReturn(['credit_note' => ['uuid' => 'second-credit-note-uuid']]);

        $invoiceData->expects(static::once())->method('upsert')->with(static::callback(
            static fn (array $data): bool => $data[0][InvoiceDataEntity::FIELD_EXTERNAL_INVOICE_UUID] === 'second-credit-note-uuid'
        ));

        $subscriber = $this->subscriber($invoiceData, $monduClient, $this->orderWithCreditItem('2026-01-02 11:00:00'));
        $subscriber->onDocumentWritten($this->documentWritten(self::SECOND_DOC, 'CN-2'));
    }

    public function testCancellingOneDocumentClosesEveryDocumentOfTheCreditNote(): void
    {
        $rows = [
            $this->row(self::INVOICE_DOC, 'invoice-uuid', null),
            $this->row(self::FIRST_DOC, 'credit-note-uuid', self::INVOICE_DOC),
            $this->row(self::SECOND_DOC, 'credit-note-uuid', self::INVOICE_DOC),
        ];
        $invoiceData = $this->invoiceDataRepository($rows);

        $cancelledRows = [];
        $invoiceData->method('update')->willReturnCallback(function (array $data) use (&$cancelledRows) {
            if (($data[0][InvoiceDataEntity::FIELD_INVOICE_STATE] ?? null) === 'cancelled') {
                $cancelledRows[$data[0]['id']] = true;
            }

            return $this->createMock(EntityWrittenContainerEvent::class);
        });

        $monduClient = $this->createMock(MonduClient::class);
        $monduClient->method('setSalesChannelId')->willReturnSelf();
        $monduClient->expects(static::once())->method('cancelCreditNote')
            ->with('invoice-uuid', 'credit-note-uuid')
            ->willReturn(['status' => 'ok']);

        $detached = [];
        $documents = $this->documentRepository($detached);

        $response = $this->controller($monduClient, $invoiceData, $documents)
            ->cancel(new Request(), self::ORDER, self::SECOND_DOC, Context::createDefaultContext());

        static::assertSame(200, $response->getStatusCode());
        static::assertSame('ok', json_decode((string) $response->getContent(), true)['status']);
        static::assertEqualsCanonicalizing([self::FIRST_DOC, self::SECOND_DOC], array_keys($detached));
        static::assertEqualsCanonicalizing(['row-' . self::FIRST_DOC, 'row-' . self::SECOND_DOC], array_keys($cancelledRows));
    }

    public function testCancellingADocumentThatWasNeverSentOnlyDetachesIt(): void
    {
        $invoiceData = $this->invoiceDataRepository([$this->row(self::INVOICE_DOC, 'invoice-uuid', null)]);

        $monduClient = $this->createMock(MonduClient::class);
        $monduClient->expects(static::never())->method('cancelCreditNote');

        $detached = [];
        $documents = $this->documentRepository($detached);

        $response = $this->controller($monduClient, $invoiceData, $documents)
            ->cancel(new Request(), self::ORDER, self::SECOND_DOC, Context::createDefaultContext());

        static::assertSame(200, $response->getStatusCode());
        static::assertSame('not_sent', json_decode((string) $response->getContent(), true)['status']);
        static::assertSame([self::SECOND_DOC], array_keys($detached));
    }

    public function testDeletingOneOfTwoDocumentsKeepsTheCreditNoteAtMondu(): void
    {
        $rows = [
            $this->row(self::INVOICE_DOC, 'invoice-uuid', null),
            $this->row(self::FIRST_DOC, 'credit-note-uuid', self::INVOICE_DOC),
            $this->row(self::SECOND_DOC, 'credit-note-uuid', self::INVOICE_DOC),
        ];

        $monduClient = $this->createMock(MonduClient::class);
        $monduClient->method('setSalesChannelId')->willReturnSelf();
        $monduClient->expects(static::never())->method('cancelCreditNote');

        $subscriber = $this->subscriber($this->invoiceDataRepository($rows), $monduClient, $this->orderWithCreditItem('2026-01-02 09:00:00'));
        $subscriber->onPreDelete($this->documentDeleted(self::SECOND_DOC));
    }

    public function testDeletingTheOnlyDocumentCancelsTheCreditNoteAtMondu(): void
    {
        $rows = [
            $this->row(self::INVOICE_DOC, 'invoice-uuid', null),
            $this->row(self::FIRST_DOC, 'credit-note-uuid', self::INVOICE_DOC),
        ];

        $monduClient = $this->createMock(MonduClient::class);
        $monduClient->method('setSalesChannelId')->willReturnSelf();
        $monduClient->expects(static::once())->method('cancelCreditNote')->with('invoice-uuid', 'credit-note-uuid');

        $subscriber = $this->subscriber($this->invoiceDataRepository($rows), $monduClient, $this->orderWithCreditItem('2026-01-02 09:00:00'));
        $subscriber->onPreDelete($this->documentDeleted(self::FIRST_DOC));
    }

    private function row(string $documentId, string $uuid, ?string $referencedDocumentId, string $createdAt = '2026-01-01 10:00:00'): InvoiceDataEntity
    {
        $document = new DocumentEntity();
        $document->setId($documentId);
        $document->setReferencedDocumentId($referencedDocumentId);

        $row = new InvoiceDataEntity();
        $row->setUniqueIdentifier('row-' . $documentId);
        $row->assign([
            'id' => 'row-' . $documentId,
            'orderId' => self::ORDER,
            'documentId' => $documentId,
            'document' => $document,
            'invoiceNumber' => $documentId,
            'externalInvoiceUuid' => $uuid,
            'createdAt' => new \DateTimeImmutable($createdAt),
        ]);

        return $row;
    }

    /**
     * An in-memory mondu_invoice_data: search() applies the criteria filters to the rows.
     *
     * @param list<InvoiceDataEntity> $rows
     *
     * @return EntityRepository&MockObject
     */
    private function invoiceDataRepository(array $rows): EntityRepository
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(function (Criteria $criteria, Context $context) use ($rows) {
            $found = array_values(array_filter($rows, fn (Entity $row): bool => $this->matchesAll($row, $criteria->getFilters())));

            return new EntitySearchResult('mondu_invoice_data', \count($found), new EntityCollection($found), null, $criteria, $context);
        });

        return $repository;
    }

    /**
     * @param array<Filter> $filters
     */
    private function matchesAll(Entity $row, array $filters): bool
    {
        foreach ($filters as $filter) {
            $matches = match (true) {
                $filter instanceof EqualsFilter => $row->get($filter->getField()) === $filter->getValue(),
                $filter instanceof EqualsAnyFilter => \in_array($row->get($filter->getField()), $filter->getValue(), true),
                $filter instanceof NotFilter => !$this->matchesAll($row, $filter->getQueries()),
                default => throw new \LogicException('Unexpected filter ' . $filter::class),
            };

            if (!$matches) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, bool> $detached filled with the ids of documents detached from their invoice
     *
     * @return EntityRepository&MockObject
     */
    private function documentRepository(array &$detached): EntityRepository
    {
        $order = new OrderEntity();
        $order->setId(self::ORDER);
        $order->setSalesChannelId('sales-channel-1');

        $document = new DocumentEntity();
        $document->setId(self::SECOND_DOC);
        $document->setReferencedDocumentId(self::INVOICE_DOC);
        $document->setConfig(['custom' => ['invoiceNumber' => 'INV-1']]);
        $document->setOrder($order);

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            static fn (Criteria $criteria, Context $context) => new EntitySearchResult('document', 1, new EntityCollection([$document]), null, $criteria, $context)
        );
        $repository->method('update')->willReturnCallback(function (array $data) use (&$detached) {
            if (\array_key_exists('referencedDocumentId', $data[0]) && $data[0]['referencedDocumentId'] === null) {
                $detached[$data[0]['id']] = true;
            }

            return $this->createMock(EntityWrittenContainerEvent::class);
        });

        return $repository;
    }

    private function controller(MonduClient $monduClient, EntityRepository $invoiceData, EntityRepository $documents): CreditNoteController
    {
        $controller = new CreditNoteController(
            $monduClient,
            $this->createMock(EntityRepository::class),
            $invoiceData,
            $this->createMock(EntityRepository::class),
            $documents
        );
        $controller->setContainer($this->createMock(ContainerInterface::class));

        return $controller;
    }

    private function orderWithCreditItem(string $createdAt): OrderEntity
    {
        $credit = new OrderLineItemEntity();
        $credit->setId('credit-1');
        $credit->setType(LineItem::CREDIT_LINE_ITEM_TYPE);
        $credit->setQuantity(1);
        $credit->setPrice(new CalculatedPrice(-5.0, -5.0, new CalculatedTaxCollection(), new TaxRuleCollection()));
        $credit->setCreatedAt(new \DateTimeImmutable($createdAt));

        $order = new OrderEntity();
        $order->setId(self::ORDER);
        $order->setVersionId('order-version');
        $order->setSalesChannelId('sales-channel-1');
        $order->setLineItems(new OrderLineItemCollection([$credit]));

        return $order;
    }

    private function subscriber(EntityRepository $invoiceData, MonduClient $monduClient, OrderEntity $order): CreditNoteSubscriber
    {
        $orders = $this->createMock(EntityRepository::class);
        $orders->method('search')->willReturnCallback(
            static fn (Criteria $criteria, Context $context) => new EntitySearchResult('order', 1, new EntityCollection([$order]), null, $criteria, $context)
        );

        return new CreditNoteSubscriber(
            $orders,
            $this->createMock(EntityRepository::class),
            $invoiceData,
            $monduClient,
            new NullLogger(),
            $this->createMock(ConfigService::class)
        );
    }

    private function documentWritten(string $documentId, string $creditNoteNumber): EntityWrittenEvent
    {
        $payload = [
            'id' => $documentId,
            'orderId' => self::ORDER,
            'referencedDocumentId' => self::INVOICE_DOC,
            'config' => [
                'name' => 'credit_note',
                'custom' => ['creditNoteNumber' => $creditNoteNumber, 'invoiceNumber' => 'INV-1'],
            ],
        ];

        return new EntityWrittenEvent(
            DocumentDefinition::ENTITY_NAME,
            [new EntityWriteResult($documentId, $payload, DocumentDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT)],
            Context::createDefaultContext()
        );
    }

    private function documentDeleted(string $documentId): PreWriteValidationEvent
    {
        $command = $this->createMock(DeleteCommand::class);
        $command->method('getEntityName')->willReturn(DocumentDefinition::ENTITY_NAME);
        $command->method('getPrimaryKey')->willReturn(['id' => hex2bin($documentId)]);

        return new PreWriteValidationEvent(WriteContext::createFromContext(Context::createDefaultContext()), [$command]);
    }
}
