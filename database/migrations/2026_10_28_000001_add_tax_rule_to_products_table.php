<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The state tax rule the ERP would apply to a product (ProductUtil::getProductTax, sent by the product sync),
 * for showing each customer the tax on product lists: `tax_amount` for every `tax_per_quantity` units, charged
 * to customers in `tax_state` (null: every state). Null amount: no tax.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedInteger('tax_rule_id')->nullable()->after('sale_price');
            $table->string('tax_name', 191)->nullable()->after('tax_rule_id');
            $table->string('tax_state', 100)->nullable()->after('tax_name');
            $table->decimal('tax_amount', 12, 4)->nullable()->after('tax_state');
            $table->unsignedInteger('tax_per_quantity')->nullable()->after('tax_amount');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['tax_rule_id', 'tax_name', 'tax_state', 'tax_amount', 'tax_per_quantity']);
        });
    }
};
