<?php

namespace App\Providers;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Drug;
use App\Models\DrugBatch;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\Supplier;
use App\Models\SubCategory;
use App\Models\User;
use App\Observers\AuditObserver;
use App\Repositories\User\UserRepository;
use App\Repositories\User\UserRepositoryInterface;
use App\Support\StoreContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(StoreContext::class);

        $this->app->bind(
            UserRepositoryInterface::class,
            UserRepository::class
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach ([
            Category::class,
            Customer::class,
            Drug::class,
            DrugBatch::class,
            Purchase::class,
            Sale::class,
            SaleItem::class,
            \App\Models\SalePayment::class,
            SaleReturn::class,
            SaleReturnItem::class,
            Supplier::class,
            SubCategory::class,
            User::class,
            \App\Models\PurchaseItem::class,
            \App\Models\StockMovement::class,
            \Spatie\Permission\Models\Role::class,
        ] as $model) {
            $model::observe(AuditObserver::class);
        }

        RateLimiter::for('login', function (Request $request) {
            $username = strtolower(
                trim((string) $request->input('username'))
            );

            return Limit::perMinute(5)->by($username. '|' . $request->ip());
        });
    }
}
