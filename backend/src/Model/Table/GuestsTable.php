<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\Http\Exception\BadRequestException;
use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * Guests model. Expanded by the Guests module; created here because
 * Reservations reference it (fallback table classes are disabled).
 *
 * @method \App\Model\Entity\Guest newEmptyEntity()
 * @method \App\Model\Entity\Guest get(mixed $primaryKey, array $options = [])
 */
class GuestsTable extends Table
{
    public const TYPES = ['local', 'foreign'];

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('guests');
        $this->setDisplayField('full_name');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->belongsTo('Properties');
        $this->hasMany('Reservations');
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator instance.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->requirePresence('property_id', 'create')
            ->integer('property_id');

        $validator
            ->scalar('full_name')
            ->maxLength('full_name', 191)
            ->requirePresence('full_name', 'create')
            ->notEmptyString('full_name');

        $validator->inList('guest_type', self::TYPES);

        $validator
            ->email('email')
            ->allowEmptyString('email');

        $validator
            ->maxLength('contact_number', 50)
            ->allowEmptyString('contact_number');

        $validator
            ->maxLength('address', 255)
            ->allowEmptyString('address');

        return $validator;
    }

    /**
     * Find existing guests in a property that look like the same person:
     * the name matches AND (email matches OR contact number matches). Used to
     * warn about — and avoid — duplicate guest records. Returns an empty list
     * when there is no contact point to match on (we won't merge two same-named
     * people on name alone).
     *
     * @return array<\App\Model\Entity\Guest>
     */
    public function findDuplicates(
        int $propertyId,
        string $fullName,
        ?string $email = null,
        ?string $contact = null,
        ?int $excludeId = null,
    ): array {
        $fullName = trim($fullName);
        $email = trim((string)$email);
        $contact = trim((string)$contact);
        if ($fullName === '' || ($email === '' && $contact === '')) {
            return [];
        }

        // full_name compares case-insensitively via the column's CI collation.
        $query = $this->find()->where([
            'Guests.property_id' => $propertyId,
            'Guests.full_name' => $fullName,
            // A merged guest is never a look-alike to match (A7, M8).
            'Guests.merged_into_id IS' => null,
        ]);

        $or = [];
        if ($email !== '') {
            $or['Guests.email'] = $email;
        }
        if ($contact !== '') {
            $or['Guests.contact_number'] = $contact;
        }
        $query->where(fn($exp) => $exp->or($or));

        if ($excludeId !== null) {
            $query->where(['Guests.id !=' => $excludeId]);
        }

        return $query->all()->toList();
    }

    /**
     * Refuse a new record on a guest who was merged into another (A7, M11):
     * 400 "This guest was merged into <name>." Reads by id never call this.
     *
     * @param int $guestId The guest the record would name.
     * @throws \Cake\Http\Exception\BadRequestException When the guest is merged.
     */
    public function assertActive(int $guestId): void
    {
        $guest = $this->find()->select(['Guests.id', 'Guests.merged_into_id'])
            ->where(['Guests.id' => $guestId])->first();
        if ($guest !== null && $guest->get('merged_into_id') !== null) {
            throw new BadRequestException(
                sprintf('This guest was merged into %s.', $this->nameOf((int)$guest->get('merged_into_id'))),
            );
        }
    }

    /**
     * The survivor and every guest merged into it (A7, M2). One level by
     * construction (M4), so this is one query.
     *
     * @param int $survivorId The survivor.
     * @return list<int> The survivor first, then the merged guests by id.
     */
    public function familyIds(int $survivorId): array
    {
        $merged = $this->find()->select(['Guests.id'])->where(['Guests.merged_into_id' => $survivorId])
            ->orderBy(['Guests.id' => 'ASC'])->all();
        $ids = [$survivorId];
        foreach ($merged as $row) {
            $ids[] = (int)$row->id;
        }

        return $ids;
    }

    /**
     * A guest's name, or null when there is no such guest.
     */
    public function nameOf(int $guestId): ?string
    {
        $row = $this->find()->select(['Guests.full_name'])->where(['Guests.id' => $guestId])->first();

        return $row === null ? null : (string)$row->get('full_name');
    }
}
