<?php

declare(strict_types=1);

use App\Models\User;
use App\Repositories\Contracts\PrivacyAuditRepositoryInterface;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $audit = app(PrivacyAuditRepositoryInterface::class);

        User::withTrashed()
            ->whereNotNull('anonymized_at')
            ->lazyById()
            ->each(fn (User $subject) => $audit->expungeSubjectPii($subject));
    }

    public function down(): void
    {
        // Irreversível: a PII expurgada do activity_log não se recupera.
    }
};
