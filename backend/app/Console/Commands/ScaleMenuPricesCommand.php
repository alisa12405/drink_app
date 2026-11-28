<?php

namespace App\Console\Commands;

use App\Models\Drink;
use App\Models\Topping;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ScaleMenuPricesCommand extends Command
{
    protected $signature = 'menu:scale-prices {factor : Hệ số nhân giá (VD: 0.1 để giảm 10 lần, 10 để khôi phục)}';

    protected $description = 'Nhân toàn bộ giá đồ uống, phụ thu size tùy chỉnh và topping theo hệ số (không đụng đơn hàng cũ)';

    public function handle(): int
    {
        $rawFactor = $this->argument('factor');

        if (! is_numeric($rawFactor) || (float) $rawFactor <= 0) {
            $this->error('Hệ số factor phải là số dương (ví dụ: 0.1 hoặc 10).');

            return self::FAILURE;
        }

        $factor = (float) $rawFactor;
        $scaledDrinks = 0;
        $scaledToppings = 0;

        DB::transaction(function () use ($factor, &$scaledDrinks, &$scaledToppings): void {
            Drink::query()->withTrashed()->get()->each(function (Drink $drink) use ($factor, &$scaledDrinks): void {
                $drink->price = max(0, round((float) $drink->price * $factor));

                if (is_array($drink->size_options) && $drink->size_options !== []) {
                    $updatedSizes = [];
                    foreach ($drink->size_options as $sizeKey => $surcharge) {
                        if (is_numeric($surcharge)) {
                            $updatedSizes[$sizeKey] = (int) max(0, round((float) $surcharge * $factor));
                        }
                    }
                    $drink->size_options = $updatedSizes;
                }

                $drink->save();
                $scaledDrinks++;
            });

            Topping::query()->withTrashed()->get()->each(function (Topping $topping) use ($factor, &$scaledToppings): void {
                $topping->price = max(0, round((float) $topping->price * $factor));
                $topping->save();
                $scaledToppings++;
            });
        });

        $this->info("Đã nhân giá theo hệ số {$factor}: {$scaledDrinks} đồ uống, {$scaledToppings} topping.");

        return self::SUCCESS;
    }
}
