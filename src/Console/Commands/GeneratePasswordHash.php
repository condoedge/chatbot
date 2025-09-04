<?php

namespace Condoedge\Chatbot\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class GeneratePasswordHash extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'password:hash {password : The password to hash}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate a bcrypt hash for a password that can be used for manual database insertion';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $password = $this->argument('password');
        
        if (empty($password)) {
            $this->error('Password cannot be empty.');
            return 1;
        }

        $hashedPassword = Hash::make($password);
        
        $this->info('Password: ' . $password);
        $this->info('Hashed password: ' . $hashedPassword);
        $this->line('');
        $this->comment('You can use this hash in your database:');
        $this->line("UPDATE users SET password = '{$hashedPassword}' WHERE email = 'user@example.com';");
        
        return 0;
    }
}