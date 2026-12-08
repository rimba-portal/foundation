<?php

declare(strict_types=1);

namespace Rimba\Foundation\Http\UI\Lobby\Pages;

use BackedEnum;
use Filament\Auth\MultiFactor\Contracts\MultiFactorAuthenticationProvider;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Rimba\Who\Components\WebCam;
use Rimba\Who\Models\FaceProfile;
use Rimba\Who\Models\UserAuth;
use RuntimeException;

class Dashboard extends BaseDashboard
{
    protected static string|BackedEnum|null $navigationIcon = 'bites-l-profile';

    protected static ?string $navigationLabel = 'Profile';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'User Profile';

    protected ?string $subheading = 'Complete your profile and security setup.';

    protected string $view = 'bites::lobby.onboarding';

    public ?array $data = [];

    public function mount(): void
    {
        $user = auth()->user();
        $userAuth = $this->userAuth();
        $faceProfile = $this->faceProfile();

        $this->form->fill([
            ...Arr::only($userAuth->attributes ?? [], ['phone', 'address', 'emergency_contact', 'preferred_language']),
            'fullname' => $user->name,
            'personal_email' => $user->email,
            'photo' => $this->profilePhoto($faceProfile),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Wizard::make([
                    Wizard\Step::make('Profile')
                        ->schema([
                            TextInput::make('fullname')->disabled()->dehydrated(false),
                            TextInput::make('phone')->tel()->required(),
                            Textarea::make('address')->rows(3),
                            TextInput::make('emergency_contact'),
                            TextInput::make('preferred_language'),
                            TextInput::make('personal_email')->email()->disabled()->dehydrated(false),
                        ])
                        ->afterValidation(fn () => $this->saveProfile()),
                    Wizard\Step::make('Photo')
                        ->schema([
                            WebCam::make('photo')->label('Profile Photo')->descriptorStatePath('data.face_descriptor')->required(),
                            Hidden::make('face_descriptor'),
                        ])
                        ->afterValidation(fn () => $this->savePhoto()),
                    Wizard\Step::make('Recovery TOTP')
                        ->schema([
                            Section::make('Recovery Authenticator')
                                ->compact()->divided()
                                ->schema(
                                    collect(Filament::getMultiFactorAuthenticationProviders())
                                        ->map(
                                            fn (MultiFactorAuthenticationProvider $provider): Group => Group::make(
                                                $provider->getManagementSchemaComponents()
                                            )->statePath($provider->getId())
                                        )
                                        ->all()
                                ),
                        ]),
                ])->submitAction(new HtmlString('<button type="submit" class="fi-btn fi-color-primary">Complete setup</button>')),
            ])
            ->statePath('data');
    }

    public function finish(): void
    {
        $this->form->getState();
        $this->saveProfile();
        $this->savePhoto();

        $userAuth = $this->userAuth()->fresh();
        if (! $userAuth->hasTotp()) {
            Notification::make()
                ->title('Set up your recovery authenticator before completing setup.')
                ->danger()
                ->send();
            throw ValidationException::withMessages([
                'data.app' => 'Set up your recovery authenticator before completing setup.',
            ]);
        }

        $userAuth->markSetupCompleted();
        $this->redirect(filament()->getUrl());
    }

    protected function saveProfile(): void
    {
        $userAuth = $this->userAuth();
        $profile = Arr::only($this->data ?? [], ['phone', 'address', 'emergency_contact', 'preferred_language']);
        $attributes = Arr::except($userAuth->attributes ?? [], ['fullname', 'personal_email']);
        $userAuth->update(['attributes' => array_merge($attributes, $profile)]);
    }

    protected function savePhoto(): void
    {
        $user = auth()->user();
        $faceProfile = $this->faceProfile();
        $photo = $this->data['photo'] ?? null;
        $disk = Storage::disk('public');
        $oldPath = $this->storedPhotoPath($faceProfile?->image_url);

        if ($photo !== null && $photo === $faceProfile?->image_url && $this->isValidDescriptor($faceProfile->face_descriptor) && ($oldPath === null || $disk->exists($oldPath))) {
            return;
        }

        $legacyPath = $faceProfile instanceof FaceProfile && $faceProfile->image_url === null ? $this->legacyPhotoPath() : null;
        $isLegacyPhoto = $legacyPath !== null && $photo === $legacyPath && $disk->exists($legacyPath);
        $descriptor = $isLegacyPhoto ? $faceProfile->face_descriptor : ($this->data['face_descriptor'] ?? null);
        if (! $this->isValidDescriptor($descriptor)) {
            throw ValidationException::withMessages(['data.photo' => 'Capture a photo with exactly one visible face.']);
        }

        if ($isLegacyPhoto) {
            $image = $disk->get($legacyPath);
            if (! is_string($image)) {
                throw new RuntimeException('Unable to read the existing profile photo.');
            }
        } else {
            if (! is_string($photo) || strlen($photo) > 2800000 || ! str_starts_with($photo, 'data:image/jpeg;base64,')) {
                throw ValidationException::withMessages(['data.photo' => 'Capture a valid JPEG photo.']);
            }

            $image = base64_decode(substr($photo, strlen('data:image/jpeg;base64,')), true);
            $size = $image === false ? false : @getimagesizefromstring($image);
            if ($size === false || $size[2] !== IMAGETYPE_JPEG || $size[0] > 640 || $size[1] > 640 || strlen($image) > 2000000) {
                throw ValidationException::withMessages(['data.photo' => 'The photo must be a JPEG no larger than 640 pixels and 2 MB.']);
            }
        }

        $path = $this->photoDirectory().Str::uuid().'.jpg';
        if (! $disk->put($path, $image)) {
            throw new RuntimeException('Unable to save the profile photo.');
        }

        $url = $disk->url($path);
        $saved = false;
        try {
            DB::transaction(function () use ($user, $descriptor, $url): void {
                FaceProfile::query()->updateOrCreate(
                    ['profileable_type' => $user->getMorphClass(), 'profileable_id' => $user->getKey()],
                    ['image_url' => $url, 'face_descriptor' => $descriptor],
                );
            });
            $saved = true;
        } finally {
            if (! $saved && ! $disk->delete($path)) {
                Log::warning('Unable to remove an unregistered face profile photo.', ['path' => $path]);
            }
        }

        if ($oldPath !== null && $oldPath !== $path && ! $disk->delete($oldPath)) {
            Log::warning('Unable to remove the previous face profile photo.', ['path' => $oldPath]);
        }

        $this->data['photo'] = $url;
        $this->data['face_descriptor'] = null;
    }

    protected function isValidDescriptor(mixed $descriptor): bool
    {
        if (! is_array($descriptor) || count($descriptor) !== 128 || ! array_is_list($descriptor)) {
            return false;
        }

        foreach ($descriptor as $value) {
            if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || abs($value) > 2) {
                return false;
            }
        }

        return true;
    }

    protected function faceProfile(): ?FaceProfile
    {
        return FaceProfile::query()->whereMorphedTo('profileable', auth()->user())->first();
    }

    protected function profilePhoto(?FaceProfile $profile): ?string
    {
        if (! $profile instanceof FaceProfile || ! $this->isValidDescriptor($profile->face_descriptor)) {
            return null;
        }

        if ($profile->image_url !== null) {
            $path = $this->storedPhotoPath($profile->image_url);

            return $path === null || Storage::disk('public')->exists($path) ? $profile->image_url : null;
        }

        $legacyPath = $this->legacyPhotoPath();

        return Storage::disk('public')->exists($legacyPath) ? $legacyPath : null;
    }

    protected function photoDirectory(): string
    {
        return 'face_profile/'.hash('sha256', (string) auth()->id()).'/';
    }

    protected function storedPhotoPath(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        $directory = $this->photoDirectory();
        $prefix = rtrim(Storage::disk('public')->url($directory), '/').'/';
        if (! str_starts_with($url, $prefix)) {
            return null;
        }

        $filename = substr($url, strlen($prefix));

        return preg_match('/\A[0-9a-f-]{36}\.jpg\z/i', $filename) ? $directory.$filename : null;
    }

    protected function legacyPhotoPath(): string
    {
        $email = auth()->user()->email;
        if (! is_string($email) || $email === '' || strlen($email) > 240 || preg_match('/[\/\\\\\x00-\x1f\x7f]/', $email)) {
            throw ValidationException::withMessages(['data.photo' => 'Your email cannot be used as a photo filename.']);
        }

        return 'images/user/'.$email.'.jpg';
    }

    protected function userAuth(): UserAuth
    {
        $user = auth()->user();

        return UserAuth::firstOrCreate(
            ['user_id' => $user->id],
            ['auth_provider' => 'local', 'auth_identifier' => $user->email],
        );
    }
}
