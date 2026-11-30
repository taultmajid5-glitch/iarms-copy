<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Projects Table
        Schema::create('afs_projects', function (Blueprint $table) {
            $table->string('id')->primary(); // e.g. "CLOSING PROJECT|IP BAYAN|2026"
            $table->string('project_name');
            $table->string('site_name')->default('HEAD OFFICE');
            $table->string('year')->default('2026');
            $table->text('sheet_url')->nullable();
            $table->string('status')->default('pending');
            $table->integer('row_count')->default(0);
            $table->timestamp('last_synced_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['project_name', 'site_name', 'year']);
        });

        // 2. Findings / Custom Rows Table
        Schema::create('afs_findings', function (Blueprint $table) {
            $table->id();
            $table->integer('row_id')->nullable();
            $table->string('no')->nullable();
            $table->string('project_audit')->nullable();
            $table->string('site')->nullable();
            $table->string('periode_audit')->nullable();
            // Kolom yang isinya bebas dari Google Sheet memakai text() karena PostgreSQL
            // menegakkan batas VARCHAR(255) (SQLite mengabaikannya).
            $table->text('department')->nullable();
            $table->text('problem_finding')->nullable();
            $table->text('detail_temuan')->nullable();
            $table->text('dokumentasi_temuan')->nullable();
            $table->text('kriteria')->nullable();
            $table->string('kategori')->nullable();
            $table->text('rekomendasi')->nullable();
            $table->string('status')->default('OPEN');
            $table->text('pic_site')->nullable();
            $table->text('pic_ho')->nullable();
            $table->string('due_date')->nullable();
            $table->text('remarks')->nullable();
            $table->text('dokumentasi_closing')->nullable();
            $table->text('reviewed_closing_user')->nullable();
            $table->text('reviewed_closing_ia')->nullable();
            $table->text('note')->nullable();
            $table->json('raw_attributes')->nullable();
            $table->timestamps();

            $table->index(['project_audit', 'site', 'periode_audit']);
            $table->index('status');
            $table->index('kategori');
            $table->index('no');
        });

        // 3. Risk Register Table
        Schema::create('risk_registers', function (Blueprint $table) {
            $table->id();
            $table->string('risk_number')->unique();
            $table->string('code')->nullable();
            $table->string('site')->nullable();
            $table->string('department')->nullable();
            $table->text('company_objective')->nullable();
            $table->text('kpi_objective')->nullable();
            $table->text('business_process')->nullable();
            $table->text('activity')->nullable();
            $table->text('risk_description')->nullable();
            $table->text('top10_risk')->nullable();
            $table->text('executive_category')->nullable();
            $table->text('loss_event')->nullable();
            $table->text('inherent_notes')->nullable();
            $table->text('inherent_worst_case')->nullable();
            $table->text('inherent_fin_impact')->nullable();
            $table->string('inherent_impact')->nullable();
            $table->string('inherent_likelihood')->nullable();
            $table->string('inherent_risk_level')->default('Medium');
            $table->text('control_description')->nullable();
            $table->text('control_status')->nullable();
            $table->text('control_effectiveness')->nullable();
            $table->text('residual_notes')->nullable();
            $table->text('residual_worst_case')->nullable();
            $table->text('residual_fin_impact')->nullable();
            $table->string('residual_impact')->nullable();
            $table->string('residual_likelihood')->nullable();
            $table->string('residual_risk_level')->default('Low');
            $table->text('treatment_plan')->nullable();
            $table->text('pic')->nullable();
            $table->string('due_date')->nullable();
            $table->text('expected_impact')->nullable();
            $table->string('expected_likelihood')->nullable();
            $table->string('expected_risk_level')->nullable();
            $table->json('raw_data')->nullable();
            $table->timestamps();

            $table->index('site');
            $table->index('department');
            $table->index('inherent_risk_level');
            $table->index('residual_risk_level');
        });

        // 4. Master Employees Table
        Schema::create('master_employees', function (Blueprint $table) {
            $table->id();
            $table->string('nik')->unique();
            $table->string('name');
            $table->text('job_title')->nullable()->default('Staff');
            $table->string('department')->nullable()->default('Umum');
            $table->string('site')->nullable()->default('BAYAN');
            $table->string('join_date')->nullable();
            $table->timestamps();

            $table->index(['department', 'site']);
        });

        // 5. System State Store Table (For snapshots, permissions, deleted keys, menu configs)
        Schema::create('app_states', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->json('value')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('app_states');
        Schema::dropIfExists('master_employees');
        Schema::dropIfExists('risk_registers');
        Schema::dropIfExists('afs_findings');
        Schema::dropIfExists('afs_projects');
    }
};
