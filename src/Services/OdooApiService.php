<?php

namespace Condoedge\Chatbot\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OdooApiService
{
    protected $url;
    protected $db;
    protected $username;
    protected $password;

    public function __construct()
    {
        $this->url = config('odoo.connection.url');
        $this->db = config('odoo.connection.db');
        $this->username = config('odoo.connection.user');
        $this->password = config('odoo.connection.password');
    }

    protected function authenticate()
    {
        Log::info('Attempting Odoo authentication', [
            'url' => $this->url,
            'db' => $this->db,
            'user' => $this->username
        ]);

        // Create XML-RPC request for authentication
        $xmlRequest = '<?xml version="1.0"?>
<methodCall>
   <methodName>authenticate</methodName>
   <params>
      <param><value><string>' . htmlspecialchars($this->db) . '</string></value></param>
      <param><value><string>' . htmlspecialchars($this->username) . '</string></value></param>
      <param><value><string>' . htmlspecialchars($this->password) . '</string></value></param>
      <param><value><struct></struct></value></param>
   </params>
</methodCall>';

        $response = Http::withOptions([
            'verify' => false, // Disable SSL verification for development
            'timeout' => 30,
        ])->withHeaders([
            'Content-Type' => 'text/xml',
            'User-Agent' => 'CondoEdge XML-RPC Client'
        ])->withBody($xmlRequest, 'text/xml')->post("{$this->url}/xmlrpc/2/common");

        Log::info('Odoo authentication response', [
            'status' => $response->status(),
            'successful' => $response->successful(),
            'body' => $response->body()
        ]);

        if ($response->failed()) {
            Log::error('Odoo authentication failed.', [
                'status' => $response->status(),
                'response' => $response->body(),
                'url' => "{$this->url}/xmlrpc/2/common"
            ]);
            return null;
        }

        // Parse XML-RPC response
        $xmlBody = $response->body();
        
        // Check for XML-RPC fault
        if (strpos($xmlBody, '<fault>') !== false) {
            Log::error('Odoo authentication XML-RPC fault', ['response' => $xmlBody]);
            return null;
        }
        
        // Extract the UID from the XML response
        preg_match('/<value><int>(\d+)<\/int><\/value>/', $xmlBody, $matches);
        
        if (isset($matches[1]) && is_numeric($matches[1])) {
            $uid = (int) $matches[1];
            Log::info('Odoo authentication successful', ['uid' => $uid]);
            return $uid;
        } else {
            Log::error('Could not extract UID from XML response', ['response' => $xmlBody]);
            return null;
        }
    }

    public function createPartner(array $data)
    {
        return $this->execute('res.partner', 'create', [$data]);
    }

    public function createLead(array $data)
    {
        return $this->execute('crm.lead', 'create', [$data]);
    }

    protected function execute(string $model, string $method, array $args)
    {
        $uid = $this->authenticate();

        if (!$uid) {
            return null;
        }

        // Build XML-RPC request for execute_kw
        // The args should be passed as a single array parameter
        $argsXml = '<param><value><array><data>';
        foreach ($args as $arg) {
            if (is_array($arg)) {
                $argsXml .= '<value><struct>';
                foreach ($arg as $key => $value) {
                    $valueType = is_numeric($value) && !is_string($value) ? 'int' : 'string';
                    $argsXml .= '<member><name>' . htmlspecialchars($key) . '</name><value><' . $valueType . '>' . htmlspecialchars($value) . '</' . $valueType . '></value></member>';
                }
                $argsXml .= '</struct></value>';
            } else {
                $valueType = is_numeric($arg) && !is_string($arg) ? 'int' : 'string';
                $argsXml .= '<value><' . $valueType . '>' . htmlspecialchars($arg) . '</' . $valueType . '></value>';
            }
        }
        $argsXml .= '</data></array></value></param>';

        $xmlRequest = '<?xml version="1.0"?>
<methodCall>
   <methodName>execute_kw</methodName>
   <params>
      <param><value><string>' . htmlspecialchars($this->db) . '</string></value></param>
      <param><value><int>' . $uid . '</int></value></param>
      <param><value><string>' . htmlspecialchars($this->password) . '</string></value></param>
      <param><value><string>' . htmlspecialchars($model) . '</string></value></param>
      <param><value><string>' . htmlspecialchars($method) . '</string></value></param>
      ' . $argsXml . '
   </params>
</methodCall>';

        $response = Http::withOptions([
            'verify' => false,
            'timeout' => 30,
        ])->withHeaders([
            'Content-Type' => 'text/xml',
            'User-Agent' => 'CondoEdge XML-RPC Client'
        ])->withBody($xmlRequest, 'text/xml')->post("{$this->url}/xmlrpc/2/object");

        if ($response->failed()) {
            Log::error("Odoo API call failed for model {$model} and method {$method}.", [
                'status' => $response->status(),
                'response' => $response->body(),
            ]);
            return null;
        }

        $xmlBody = $response->body();
        
        // Check for XML-RPC fault
        if (strpos($xmlBody, '<fault>') !== false) {
            Log::error("Odoo API call XML-RPC fault for model {$model} and method {$method}.", [
                'response' => $xmlBody
            ]);
            return null;
        }

        // For create method, extract the created ID
        if ($method === 'create') {
            preg_match('/<value><int>(\d+)<\/int><\/value>/', $xmlBody, $matches);
            if (isset($matches[1])) {
                return (int) $matches[1];
            }
        }

        Log::info("Odoo API call successful for model {$model} and method {$method}.", [
            'response' => $xmlBody
        ]);

        return true; // For now, return true if no specific result parsing is needed
    }
}
