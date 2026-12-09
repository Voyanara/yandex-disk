<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Publication\Domain;

use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * Who may open a published resource and how: everyone with the link, the employees of an organisation, or a user,
 * group or department of a Yandex 360 organisation. Personal access is stronger than the access of everyone.
 *
 * Build one with the named constructors; reading settings gives them back from the API.
 *
 * @see https://yandex.ru/dev/disk-api/doc/ru/reference/public-settings-change
 */
final readonly class PublicAccess
{
    /** Everyone with the link (macro "all"). */
    public const string EVERYONE = 'all';

    /** Employees of one organisation (macro "employees"). */
    public const string EMPLOYEES = 'employees';

    /**
     * @param string      $type   "macro", "user", "group", "department" or another value of the API
     * @param string|null $id     the user, group or department; ids stay strings, they may exceed PHP_INT_MAX
     * @param string|null $macro  for "macro": "all" or "employees"
     * @param int|null    $orgId  the organisation of "employees" (and of the subject, when the API reports it)
     */
    private function __construct(
        public string $type,
        public PublicRight $right,
        public ?string $id = null,
        public ?string $macro = null,
        public ?int $orgId = null,
    ) {}

    /**
     * @throws InvalidValue for a right that cannot be given
     */
    public static function everyone(PublicRight $right): self
    {
        return new self('macro', self::checked($right, true), macro: self::EVERYONE);
    }

    /**
     * @throws InvalidValue for a right that cannot be given or a non-positive organisation
     */
    public static function employees(int $orgId, PublicRight $right): self
    {
        return new self('macro', self::checked($right, true), macro: self::EMPLOYEES, orgId: self::positive($orgId, 'organisation'));
    }

    /**
     * @param int|string $id the uid of an employee
     *
     * @throws InvalidValue for a malformed id or a right other than Read and Write
     */
    public static function user(int|string $id, PublicRight $right): self
    {
        return new self('user', self::checked($right, false), id: self::id($id));
    }

    /**
     * @throws InvalidValue for a malformed id or a right other than Read and Write
     */
    public static function group(int|string $id, PublicRight $right): self
    {
        return new self('group', self::checked($right, false), id: self::id($id));
    }

    /**
     * @throws InvalidValue for a malformed id or a right other than Read and Write
     */
    public static function department(int|string $id, PublicRight $right): self
    {
        return new self('department', self::checked($right, false), id: self::id($id));
    }

    /**
     * An access as the API reported it: unknown types and rights are kept, nothing is refused.
     */
    public static function fromApi(string $type, PublicRight $right, ?string $id, ?string $macro, ?int $orgId): self
    {
        return new self($type, $right, $id, $macro, $orgId);
    }

    /**
     * The object of the PATCH body: {"type", "id"|"macros", "org_id", "rights"}.
     *
     * @return array<string, mixed>
     */
    public function toApi(): array
    {
        $data = ['type' => $this->type];
        if ($this->id !== null) {
            // The API takes numeric ids as numbers; a uid beyond PHP_INT_MAX is sent as written.
            $data['id'] = ctype_digit($this->id) && (string) (int) $this->id === $this->id ? (int) $this->id : $this->id;
        }

        if ($this->macro !== null) {
            $data['macros'] = [$this->macro];
        }

        if ($this->orgId !== null && $this->macro === self::EMPLOYEES) {
            $data['org_id'] = $this->orgId;
        }

        $data['rights'] = [$this->right->value];

        return $data;
    }

    /**
     * @throws InvalidValue
     */
    private static function checked(PublicRight $right, bool $forEveryone): PublicRight
    {
        $personal = $right === PublicRight::Read || $right === PublicRight::Write;
        if ($right === PublicRight::Unknown || (!$forEveryone && !$personal)) {
            throw new InvalidValue(\sprintf('Invalid public access right "%s" here.', $right->value));
        }

        return $right;
    }

    /**
     * @throws InvalidValue
     */
    private static function id(int|string $id): string
    {
        $id = (string) $id;
        if (preg_match('/\A[1-9][0-9]{0,30}\z|\A0\z/', $id) !== 1) {
            throw new InvalidValue('Invalid public access subject: expected a numeric id.');
        }

        return $id;
    }

    /**
     * @throws InvalidValue
     */
    private static function positive(int $value, string $what): int
    {
        if ($value < 1) {
            throw new InvalidValue(\sprintf('Invalid %s id %d: expected a positive number.', $what, $value));
        }

        return $value;
    }
}
