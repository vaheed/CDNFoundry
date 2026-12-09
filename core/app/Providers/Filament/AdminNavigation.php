<?php

namespace App\Providers\Filament;

use App\Filament\Admin\Pages\AdminDashboard;
use App\Filament\Admin\Pages\AssistantSettings;
use App\Filament\Admin\Pages\FirstRunSetup;
use App\Filament\Admin\Pages\PlatformSettings;
use App\Filament\Admin\Pages\RequestLogs;
use App\Filament\Admin\Pages\SystemDnsIdentity;
use App\Filament\Admin\Pages\Telemetry;
use App\Filament\Admin\Resources\AuditLogs\AuditLogResource;
use App\Filament\Admin\Resources\DnsClusters\DnsClusterResource;
use App\Filament\Admin\Resources\EdgePools\EdgePoolResource;
use App\Filament\Admin\Resources\Edges\EdgeResource;
use App\Filament\Admin\Resources\Operations\OperationResource;
use App\Filament\Admin\Resources\PlatformRulesets\PlatformRulesetResource;
use App\Filament\Admin\Resources\UpdateRequests\UpdateRequestResource;
use App\Filament\Admin\Resources\Users\UserResource;
use App\Filament\Domain\Resources\Domains\DomainResource;
use App\Filament\Shared\Pages\ApiTokens;
use App\Filament\Shared\Pages\Assistant;
use App\Filament\Shared\Pages\NotificationChannels;
use App\Support\GrafanaExploreUrl;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;

/**
 * The administrator sidebar: the four screens used every day sit at the top level, everything else is behind four
 * collapsible groups. The group holding the open page expands by itself. Grouped items carry no icon because Filament
 * allows an icon on the group or on its items, not both.
 */
final class AdminNavigation
{
    public static function build(NavigationBuilder $builder): NavigationBuilder
    {
        $builder->items([
            ...self::items([AdminDashboard::class, DomainResource::class, OperationResource::class, Assistant::class], keepIcons: true),
        ]);

        return $builder->groups([
            self::group('Monitoring', 'phosphor-pulse', [
                ...self::items([Telemetry::class, RequestLogs::class]),
                self::liveOperationalLogs(),
            ]),
            self::group('Infrastructure', 'phosphor-squares-four', self::items([
                EdgeResource::class, EdgePoolResource::class, DnsClusterResource::class, SystemDnsIdentity::class,
            ])),
            self::group('Security and access', 'phosphor-shield-check', self::items([
                UserResource::class, PlatformRulesetResource::class, UpdateRequestResource::class, ApiTokens::class, AuditLogResource::class,
            ])),
            self::group('Settings', 'phosphor-sliders-horizontal', self::items([
                PlatformSettings::class, AssistantSettings::class, NotificationChannels::class, FirstRunSetup::class,
            ])),
        ]);
    }

    /** @param  list<NavigationItem>  $items */
    private static function group(string $label, string $icon, array $items): NavigationGroup
    {
        return NavigationGroup::make($label)->icon($icon)->collapsed()->items($items);
    }

    /**
     * @param  list<class-string>  $classes
     * @return list<NavigationItem>
     */
    private static function items(array $classes, bool $keepIcons = false): array
    {
        $items = [];
        foreach ($classes as $class) {
            if (! $class::shouldRegisterNavigation() || ! $class::canAccess()) {
                continue;
            }
            foreach ($class::getNavigationItems() as $item) {
                $items[] = $keepIcons ? $item : $item->icon(null)->activeIcon(null);
            }
        }

        return $items;
    }

    private static function liveOperationalLogs(): NavigationItem
    {
        return NavigationItem::make('Live operational logs')
            ->url(fn (): ?string => app(GrafanaExploreUrl::class)->configuredOperationalLogs(), shouldOpenInNewTab: true)
            ->visible(fn (): bool => filled(app(GrafanaExploreUrl::class)->configuredOperationalLogs()));
    }
}
