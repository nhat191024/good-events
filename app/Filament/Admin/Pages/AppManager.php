<?php

namespace App\Filament\Admin\Pages;

use App\Enum\NavigationGroup;
use App\Settings\AppSettings;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class AppManager extends SettingsPage
{
    use HasPageShield;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string $settings = AppSettings::class;

    public static function getNavigationGroup(): ?string
    {
        return NavigationGroup::SETTINGS->value;
    }

    public static function getNavigationLabel(): string
    {
        return __('admin/setting.app');
    }

    public function getTitle(): string
    {
        return __('admin/setting.app');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('admin/setting.sections.titles.general'))
                    ->description(__('admin/setting.sections.descriptions.general'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('app_name')
                            ->label(__(__('admin/setting.fields.name')))
                            ->columnSpanFull()
                            ->required(),

                        TextInput::make('app_title')
                            ->label(__(__('admin/setting.fields.title')))
                            ->columnSpanFull()
                            ->required(),

                        Textarea::make('app_description')
                            ->label(__(__('admin/setting.fields.description')))
                            ->columnSpanFull()
                            ->required(),

                        FileUpload::make('app_logo')
                            ->label(__(__('admin/setting.fields.logo')))
                            ->image()
                            ->directory('uploads/app')
                            ->disk('public')
                            ->visibility('public')
                            ->formatStateUsing(fn ($state) => $state ? str_replace('storage/', '', $state) : null)
                            ->dehydrated(fn ($state) => filled($state))
                            ->dehydrateStateUsing(function ($state, $record) {
                                if (filled($state)) {
                                    if (str_starts_with($state, 'images/')) {
                                        return $state;
                                    }

                                    return 'storage/'.$state;
                                }

                                return $record?->app_logo ?? null;
                            }),

                        FileUpload::make('app_favicon')
                            ->label(__(__('admin/setting.fields.favicon')))
                            ->image()
                            ->directory('uploads/app')
                            ->disk('public')
                            ->visibility('public')
                            ->formatStateUsing(fn ($state) => $state ? str_replace('storage/', '', $state) : null)
                            ->dehydrated(fn ($state) => filled($state))
                            ->dehydrateStateUsing(function ($state, $record) {
                                if (filled($state)) {
                                    if (str_starts_with($state, 'images/')) {
                                        return $state;
                                    }

                                    return 'storage/'.$state;
                                }

                                return $record?->app_favicon ?? null;
                            }),
                    ]),

                Section::make(__('admin/setting.sections.titles.titles'))
                    ->description(__('admin/setting.sections.descriptions.titles'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('app_partner_title')
                            ->label(__(__('admin/setting.fields.titles.partner')))
                            ->columnSpanFull()
                            ->required(),

                        TextInput::make('app_design_title')
                            ->label(__(__('admin/setting.fields.titles.design')))
                            ->columnSpanFull()
                            ->required(),

                        TextInput::make('app_rental_title')
                            ->label(__(__('admin/setting.fields.titles.rental')))
                            ->columnSpanFull()
                            ->required(),
                    ]),

                Section::make(__('admin/setting.sections.titles.contact'))
                    ->description(__('admin/setting.sections.descriptions.contact'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('contact_hotline')
                            ->label(__(__('admin/setting.fields.contact_hotline')))
                            ->required(),

                        TextInput::make('contact_email')
                            ->label(__(__('admin/setting.fields.contact_email')))
                            ->required(),
                    ]),

                Section::make(__('admin/setting.sections.titles.socials'))
                    ->description(__('admin/setting.sections.descriptions.socials'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('social_facebook')
                            ->label(__(__('admin/setting.fields.socials.facebook')))
                            ->required(),

                        TextInput::make('social_facebook_group')
                            ->label(__(__('admin/setting.fields.socials.facebook_group')))
                            ->required(),

                        TextInput::make('social_zalo')
                            ->label(__(__('admin/setting.fields.socials.zalo')))
                            ->columnSpanFull()
                            ->required(),

                        TextInput::make('social_youtube')
                            ->label(__(__('admin/setting.fields.socials.youtube')))
                            ->required(),

                        TextInput::make('social_tiktok')
                            ->label(__(__('admin/setting.fields.socials.tiktok')))
                            ->required(),

                        TextInput::make('social_instagram')
                            ->label(__(__('admin/setting.fields.socials.instagram'))),
                    ]),
                Section::make(__('admin/setting.sections.titles.zalo'))
                    ->description(__('admin/setting.sections.descriptions.zalo'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('app_zalo_refresh_token')
                            ->label(__(__('admin/setting.fields.zalo_refresh_token')))
                            ->columnSpanFull(),
                        TextInput::make('app_zalo_token')
                            ->label(__(__('admin/setting.fields.zalo_token')))
                            ->columnSpanFull(),
                        TextInput::make('app_zalo_app_id')
                            ->label(__(__('admin/setting.fields.zalo_app_id')))
                            ->columnSpanFull(),
                        TextInput::make('app_zalo_app_secret')
                            ->label(__(__('admin/setting.fields.zalo_app_secret')))
                            ->columnSpanFull(),
                        TextInput::make('app_zalo_admin_phone')
                            ->label(__(__('admin/setting.fields.zalo_admin_phone')))
                            ->columnSpanFull(),
                        TextInput::make('app_zalo_otp_template_id')
                            ->label(__(__('admin/setting.fields.zalo_otp_template_id')))
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
