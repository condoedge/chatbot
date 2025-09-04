<?php

namespace Condoedge\Chatbot\Console\Commands;

use Condoedge\Chatbot\Services\OdooApiService;
use Illuminate\Console\Command;

class TestOdooIntegration extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'test:odoo {--test=all : Specify test type: connection, partner, lead, or all}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Test Odoo API integration (connection, partner creation, lead creation)';

    protected $odooService;

    public function __construct(OdooApiService $odooService)
    {
        parent::__construct();
        $this->odooService = $odooService;
    }

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $testType = $this->option('test');

        $this->info('🚀 Testing Odoo Integration...');
        $this->newLine();

        // Display configuration
        $this->displayConfig();

        if ($testType === 'all' || $testType === 'connection') {
            $this->testConnection();
        }

        if ($testType === 'all' || $testType === 'partner') {
            $this->testPartnerCreation();
        }

        if ($testType === 'all' || $testType === 'lead') {
            $this->testLeadCreation();
        }

        $this->newLine();
        $this->info('✅ Odoo integration testing completed!');
    }

    private function displayConfig()
    {
        $this->info('📋 Odoo Configuration:');
        $this->line('URL: ' . config('odoo.connection.url'));
        $this->line('Database: ' . config('odoo.connection.db'));
        $this->line('User: ' . config('odoo.connection.user'));
        $this->line('Password: ' . (config('odoo.connection.password') ? '[SET]' : '[NOT SET]'));
        $this->newLine();
    }

    private function testConnection()
    {
        $this->info('🔑 Testing Odoo Authentication...');

        try {
            // First test basic connectivity
            $this->line('Testing basic connectivity to: ' . config('odoo.connection.url'));

            $response = \Illuminate\Support\Facades\Http::withOptions([
                'verify' => false,
                'timeout' => 10,
            ])->get(config('odoo.connection.url').'/xmlrpc/2/common');

            $this->line('Basic connectivity: ' . ($response->successful() ? 'SUCCESS' : 'FAILED') . ' (Status: ' . $response->status() . ')');

            // Use reflection to access the protected authenticate method
            $reflection = new \ReflectionClass($this->odooService);
            $method = $reflection->getMethod('authenticate');
            $method->setAccessible(true);

            $sessionId = $method->invoke($this->odooService);

            if ($sessionId) {
                $this->info('✅ Authentication successful! Session ID: ' . substr($sessionId, 0, 20) . '...');
            } else {
                $this->error('❌ Authentication failed!');
                $this->line('Check the Laravel logs for more details');
                return false;
            }
        } catch (\Exception $e) {
            $this->error('❌ Connection error: ' . $e->getMessage());
            return false;
        }

        $this->newLine();
        return true;
    }

    private function testPartnerCreation()
    {
        $this->info('👤 Testing Partner Creation...');

        try {
            $testData = [
                'name' => 'Test Partner - ' . now()->format('Y-m-d H:i:s'),
                'email' => 'test-' . time() . '@condoedge-test.com',
                'is_company' => false,
                'supplier_rank' => 0,
                'customer_rank' => 1,
            ];

            $partnerId = $this->odooService->createPartner($testData);

            if ($partnerId) {
                $this->info('✅ Partner created successfully! ID: ' . $partnerId);
                $this->line('   Name: ' . $testData['name']);
                $this->line('   Email: ' . $testData['email']);
            } else {
                $this->error('❌ Partner creation failed!');
                return null;
            }
        } catch (\Exception $e) {
            $this->error('❌ Partner creation error: ' . $e->getMessage());
            return null;
        }

        $this->newLine();
        return $partnerId;
    }

    private function testLeadCreation()
    {
        $this->info('🎯 Testing Lead Creation...');

        // First create a partner
        $partnerId = $this->testPartnerCreation();

        if (!$partnerId) {
            $this->error('❌ Cannot test lead creation without a partner');
            return;
        }

        try {
            $testData = [
                'name' => 'Test Lead from CondoEdge Chatbot - ' . now()->format('Y-m-d H:i:s'),
                'partner_id' => $partnerId,
                'type' => 'lead',
                'description' => 'This is a test lead created via the chatbot integration test. Source: CondoEdge Chatbot',
            ];

            $leadId = $this->odooService->createLead($testData);

            if ($leadId) {
                $this->info('✅ Lead created successfully! ID: ' . $leadId);
                $this->line('   Name: ' . $testData['name']);
                $this->line('   Partner ID: ' . $partnerId);
                $this->line('   Description: ' . substr($testData['description'], 0, 50) . '...');
            } else {
                $this->error('❌ Lead creation failed!');
            }
        } catch (\Exception $e) {
            $this->error('❌ Lead creation error: ' . $e->getMessage());
        }

        $this->newLine();
    }
}
