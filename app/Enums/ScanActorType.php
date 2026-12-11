<?php

namespace App\Enums;

enum ScanActorType: string
{
    case FactoryWorker = 'factory_worker';
    case IotStation = 'iot_station';
    case CustomerGuest = 'customer_guest';
    case CustomerRegistered = 'customer_registered';

    public function label(): string
    {
        return match ($this) {
            self::FactoryWorker => 'Factory Worker',
            self::IotStation => 'Factory IoT Station',
            self::CustomerGuest => 'Guest Customer',
            self::CustomerRegistered => 'Registered Customer',
        };
    }

    public function affectsOwnership(): bool
    {
        return match ($this) {
            self::FactoryWorker, self::IotStation => false,
            self::CustomerGuest, self::CustomerRegistered => true,
        };
    }

    public function isFactory(): bool
    {
        return $this === self::FactoryWorker || $this === self::IotStation;
    }

    public static function forUserRole(UserRole $role): self
    {
        return match ($role) {
            UserRole::FactoryQa, UserRole::FactoryWorker, UserRole::FactoryAdmin => self::FactoryWorker,
            UserRole::Customer => self::CustomerRegistered,
            default => self::CustomerGuest,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }
}
