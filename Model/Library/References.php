<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Library;

use InvalidArgumentException;

class References
{
    public const CONTACTS = ['manufacturer', 'responsible'];
    public const MAX_DOCUMENTS = 10;

    public static function contactId(string $value): string
    {
        $value = trim($value);
        if ($value !== '' && !self::isId($value)) {
            throw new InvalidArgumentException((string)__('Choose a valid contact version.'));
        }
        return $value;
    }

    /** @return list<string> */
    public static function documentIds(string $value): array
    {
        if (trim($value) === '') {
            return [];
        }
        $ids = array_map('trim', explode(',', $value, self::MAX_DOCUMENTS + 1));
        if (count($ids) > self::MAX_DOCUMENTS) {
            throw new InvalidArgumentException(
                (string)__('Choose no more than %1 document versions.', self::MAX_DOCUMENTS)
            );
        }
        foreach ($ids as $id) {
            if (!self::isId($id)) {
                throw new InvalidArgumentException((string)__('Choose valid document versions.'));
            }
        }
        if (count(array_unique($ids)) !== count($ids)) {
            throw new InvalidArgumentException((string)__('Choose each document version once.'));
        }
        return $ids;
    }

    public static function isId(string $value): bool
    {
        return preg_match('/\A[1-9][0-9]{0,9}\z/D', $value) === 1 && (int)$value <= 4294967295;
    }
}
