<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use App\Event\ReasonRequiredException;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\NotFoundException;

/**
 * Suppliers (Inventory, Purchasing A3, contract P1, approved by Alleth with
 * HAG-14 item 7b): who a property buys from. Configuration: every change is a
 * `config_changes` row (entity `supplier`). The Manager and the Property
 * Owner manage them (Q7). A supplier is soft-deleted only while no purchase
 * order names it; one with orders is deactivated instead, and its contact
 * details stay for the audit trail (Q8).
 */
class SuppliersController extends AppController
{
    private const FIELDS = ['name', 'contact_person', 'phone', 'email', 'address', 'note'];

    /**
     * GET /api/suppliers[?active=1] (inventory.purchasing.view) → {suppliers}: live suppliers by
     * name, each with `order_count`.
     */
    public function index(): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::INVENTORY_PURCHASING_VIEW);
        $propertyId = $this->requiredPropertyId();
        $query = $this->fetchTable('Suppliers')->find()
            ->where(['property_id' => $propertyId, 'deleted_at IS' => null])
            ->orderBy(['name' => 'ASC', 'id' => 'ASC']);
        if (in_array($this->request->getQuery('active'), ['1', 'true'], true)) {
            $query->where(['active' => true]);
        }
        $rows = $query->all()->toList();
        $counts = $this->orderCounts($propertyId, array_map(fn($s) => (int)$s->id, $rows));
        $this->set('suppliers', array_map(fn($s) => $this->shape($s, $counts[(int)$s->id] ?? 0), $rows));
        $this->viewBuilder()->setOption('serialize', ['suppliers']);
    }

    /**
     * POST /api/suppliers {name, contact_person?, phone?, email?, address?, note?, active?}
     * (inventory.supplier.manage) → 201 {supplier}. 422 with field errors.
     */
    public function add(): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::INVENTORY_SUPPLIER_MANAGE);
        $propertyId = $this->requiredPropertyId();
        $data = $this->fieldsFrom((array)$this->request->getData());
        $suppliers = $this->fetchTable('Suppliers');
        $supplier = $suppliers->newEntity(
            ['property_id' => $propertyId] + $data,
            ['accessibleFields' => ['*' => true]],
        );
        if ($supplier->getErrors() === []) {
            $this->refuseDuplicateName($propertyId, (string)$supplier->get('name'), null);
        }
        if ($supplier->getErrors() !== [] || !$suppliers->save($supplier, $this->auditOptions())) {
            $this->respondWithErrors($supplier);

            return;
        }
        $this->response = $this->response->withStatus(201);
        $this->set('supplier', $this->shape($supplier, 0));
        $this->viewBuilder()->setOption('serialize', ['supplier']);
    }

    /**
     * PUT /api/suppliers/{id} {version, name?, contact_person?, phone?, email?, address?, note?,
     * active?} (inventory.supplier.manage) → {supplier}. 409 when the version is stale; 400 when
     * nothing changes.
     */
    public function edit(int $id): void
    {
        $this->request->allowMethod(['put', 'patch']);
        $this->authorize(Permissions::INVENTORY_SUPPLIER_MANAGE);
        $propertyId = $this->requiredPropertyId();
        $raw = (array)$this->request->getData();
        $version = $raw['version'] ?? null;
        if (!is_numeric($version)) {
            throw new BadRequestException('version is required: send the supplier\'s current version.');
        }
        $data = $this->fieldsFrom($raw);
        $suppliers = $this->fetchTable('Suppliers');
        $supplier = null;
        $suppliers->getConnection()->transactional(
            function () use ($suppliers, $propertyId, $id, $version, $data, &$supplier): void {
                $supplier = $this->supplierIn($propertyId, $id, true);
                if ((int)$version !== (int)$supplier->get('version')) {
                    throw new ConflictException('This supplier was changed meanwhile: reload it and try again.');
                }
                $suppliers->patchEntity($supplier, $data, ['accessibleFields' => ['*' => true]]);
                if (isset($data['name']) && $supplier->isDirty('name') && $supplier->getErrors() === []) {
                    $this->refuseDuplicateName($propertyId, (string)$supplier->get('name'), $id);
                }
                if ($supplier->getErrors() !== []) {
                    return;
                }
                $supplier->set('version', (int)$supplier->get('version') + 1, ['guard' => false]);
                $suppliers->saveOrFail($supplier, $this->auditOptions(true) + ['atomic' => false]);
            },
        );
        /** @var \Cake\Datasource\EntityInterface $supplier */
        if ($supplier->getErrors() !== []) {
            $this->respondWithErrors($supplier);

            return;
        }
        $this->set('supplier', $this->shape($supplier, $this->orderCounts($propertyId, [$id])[$id] ?? 0));
        $this->viewBuilder()->setOption('serialize', ['supplier']);
    }

    /**
     * DELETE /api/suppliers/{id} {reason} (inventory.supplier.manage, with a reason) → {ok}.
     * Refused (400) once any purchase order names the supplier: deactivate it instead.
     */
    public function delete(int $id): void
    {
        $this->request->allowMethod(['delete', 'post']);
        $this->authorize(Permissions::INVENTORY_SUPPLIER_MANAGE);
        $propertyId = $this->requiredPropertyId();
        $this->supplierIn($propertyId, $id, false);
        if ($this->eventContext()->reason === null) {
            throw new ReasonRequiredException();
        }
        $suppliers = $this->fetchTable('Suppliers');
        $suppliers->getConnection()->transactional(function () use ($suppliers, $propertyId, $id): void {
            $supplier = $this->supplierIn($propertyId, $id, true);
            if ($this->fetchTable('PurchaseOrders')->exists(['property_id' => $propertyId, 'supplier_id' => $id])) {
                throw new BadRequestException(
                    'This supplier has purchase orders, so it stays on record: deactivate it instead.',
                );
            }
            $this->softDelete($suppliers, $supplier);
        });
        $this->set('ok', true);
        $this->viewBuilder()->setOption('serialize', ['ok']);
    }

    /**
     * A live supplier of this property, optionally locked; 404 otherwise.
     */
    private function supplierIn(int $propertyId, int $id, bool $lock): EntityInterface
    {
        $query = $this->fetchTable('Suppliers')->find()
            ->where(['id' => $id, 'property_id' => $propertyId, 'deleted_at IS' => null]);
        if ($lock) {
            $query->epilog('FOR UPDATE');
        }
        $supplier = $query->first();
        if ($supplier === null) {
            throw new NotFoundException('Supplier not found.');
        }

        return $supplier;
    }

    /**
     * 400 when another live supplier of the property has this name.
     */
    private function refuseDuplicateName(int $propertyId, string $name, ?int $exceptId): void
    {
        $query = $this->fetchTable('Suppliers')->find()
            ->where(['property_id' => $propertyId, 'deleted_at IS' => null, 'name' => trim($name)]);
        if ($exceptId !== null) {
            $query->where(['id !=' => $exceptId]);
        }
        if ($query->count() > 0) {
            throw new BadRequestException('A supplier named ' . trim($name) . ' already exists.');
        }
    }

    /**
     * The supplier fields the request sends, trimmed; `active` as a boolean.
     *
     * @param array<string, mixed> $data Request data.
     * @return array<string, mixed>
     */
    private function fieldsFrom(array $data): array
    {
        $out = [];
        foreach (self::FIELDS as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $value = $data[$field];
            if ($value !== null && !is_string($value)) {
                throw new BadRequestException($field . ' must be text.');
            }
            $value = $value === null ? null : trim($value);
            $out[$field] = $value === '' && $field !== 'name' ? null : $value;
        }
        if (array_key_exists('active', $data)) {
            $active = is_bool($data['active']) ? $data['active']
                : filter_var($data['active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($active === null) {
                throw new BadRequestException('active must be true or false.');
            }
            $out['active'] = $active;
        }

        return $out;
    }

    /**
     * @param list<int> $ids Supplier ids.
     * @return array<int, int> Supplier id => purchase orders naming it.
     */
    private function orderCounts(int $propertyId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $query = $this->fetchTable('PurchaseOrders')->find();

        return $query->select(['supplier_id', 'n' => $query->func()->count('*')])
            ->where(['property_id' => $propertyId, 'supplier_id IN' => $ids])
            ->groupBy(['supplier_id'])->disableHydration()->all()
            ->combine('supplier_id', fn($r) => (int)$r['n'])->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    private function shape(EntityInterface $supplier, int $orderCount): array
    {
        $out = ['id' => (int)$supplier->get('id')];
        foreach (self::FIELDS as $field) {
            $out[$field] = $supplier->get($field);
        }

        return $out + [
            'active' => (bool)($supplier->get('active') ?? true),
            'order_count' => $orderCount,
            'version' => (int)($supplier->get('version') ?? 1),
        ];
    }

    /**
     * Answer 422 {errors}.
     */
    private function respondWithErrors(EntityInterface $entity): void
    {
        $this->response = $this->response->withStatus(422);
        $this->set('errors', $entity->getErrors());
        $this->viewBuilder()->setOption('serialize', ['errors']);
    }

    /**
     * The property this request acts in; 400 without one.
     */
    private function requiredPropertyId(): int
    {
        $propertyId = $this->effectivePropertyId();
        if ($propertyId === null) {
            throw new BadRequestException('property_id is required.');
        }

        return $propertyId;
    }
}
