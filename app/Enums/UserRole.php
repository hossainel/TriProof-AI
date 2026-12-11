<?php

namespace App\Enums;

enum UserRole: string
{
    case GlobalBuyer = 'global_buyer';
    case FactoryQa = 'factory_qa';
    case FactoryWorker = 'factory_worker';
    case FactoryAdmin = 'factory_admin';
    case Admin = 'admin';
    case Customer = 'customer';

    public function label(): string
    {
        return match ($this) {
            self::GlobalBuyer => 'Global Buyer',
            self::FactoryQa, self::FactoryWorker => 'Factory Worker',
            self::FactoryAdmin => 'Factory Admin',
            self::Admin => 'Administrator',
            self::Customer => 'Customer',
        };
    }

    public function labelBn(): string
    {
        return match ($this) {
            self::GlobalBuyer => 'গ্লোবাল ক্রেতা',
            self::FactoryQa, self::FactoryWorker => 'কারখানা কর্মী',
            self::FactoryAdmin => 'কারখানা অ্যাডমিন',
            self::Admin => 'অ্যাডমিন',
            self::Customer => 'গ্রাহক',
        };
    }

    public function isFactoryRole(): bool
    {
        return in_array($this, [self::FactoryQa, self::FactoryWorker, self::FactoryAdmin], true);
    }

    public function isCustomer(): bool
    {
        return $this === self::Customer;
    }

    /** @return list<string> */
    public static function factoryValues(): array
    {
        return [self::FactoryQa->value, self::FactoryWorker->value, self::FactoryAdmin->value];
    }
}
