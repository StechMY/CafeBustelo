<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Models\UserLoginLog;
use App\Support\FilamentSupportScope;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class UserIpLookup extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.user-ip-lookup';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-magnifying-glass';
    protected static ?int $navigationSort = 11;

    public static function canAccess(): bool
    {
        return UserResource::canViewAny();
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return UserResource::getNavigationGroup();
    }

    public static function getNavigationLabel(): string
    {
        return __('filament.ip_lookup');
    }

    public function getTitle(): string
    {
        return static::getNavigationLabel();
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (?string $search, int $page, int $recordsPerPage): LengthAwarePaginator {
                $users = FilamentSupportScope::applyToUsersQuery(User::query());
                $logins = FilamentSupportScope::applyToUserOwnedQuery(UserLoginLog::query())
                    ->select('user_id', 'ip_address');
                $addresses = (clone $users)->select('id as user_id', 'registered_ip as ip_address')
                    ->unionAll((clone $users)->select('id as user_id', 'last_login_ip as ip_address'))
                    ->unionAll($logins);

                $query = DB::query()->fromSub($addresses, 'addresses')
                    ->where('ip_address', '!=', '')
                    ->select('ip_address')->selectRaw('COUNT(DISTINCT user_id) AS account_count')
                    ->groupBy('ip_address')->orderByDesc('account_count')->orderBy('ip_address');
                $ip = trim($search ?? '');
                if ($ip !== '') {
                    if (filter_var($ip, FILTER_VALIDATE_IP)) {
                        $query->where('ip_address', $ip);
                    } elseif (preg_match('/^[a-f0-9:.]+$/iD', $ip)) {
                        $query->where('ip_address', 'like', $ip.'%');
                    } else {
                        $query->whereRaw('1 = 0');
                    }
                }

                return $query->paginate($recordsPerPage, page: $page)
                    ->through(fn (object $row): array => (array) $row);
            })
            ->columns([
                TextColumn::make('ip_address')->label(__('filament.ip_address'))->searchable()->copyable(),
                TextColumn::make('account_count')->label(__('filament.ip_account_count'))
                    ->color('primary')
                    ->url(fn (array $record): string => UserResource::getUrl('index', [
                        'filters' => ['ip_address' => ['ip' => $record['ip_address']]],
                    ])),
            ])
            ->paginated([25, 50, 100]);
    }
}
