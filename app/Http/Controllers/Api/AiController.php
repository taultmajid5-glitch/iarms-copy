<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class AiController extends Controller
{
    public function prioritizeRecommendations(Request $request)
    {
        try {
            $items = $request->input('items', []);
            if (!is_array($items) || empty($items)) {
                return response()->json(['success' => false, 'error' => 'Items array is required'], 400);
            }

            $apiKey = env('GEMINI_API_KEY');
            if (!$apiKey) {
                return response()->json([
                    'success' => false,
                    'message' => 'GEMINI_API_KEY tidak dikonfigurasi, sistem menggunakan algoritma internal',
                    'enrichedItems' => [],
                ]);
            }

            $promptText = "Anda adalah Chief Audit Executive (CAE) dan Pakar Manajemen Risiko Enterprise di sistem IARMS. Analisis rekomendasi temuan audit berikut dan berikan prioritas serta scoring risiko:\n\n" . json_encode($items, JSON_PRETTY_PRINT);

            $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key={$apiKey}";
            $res = Http::timeout(30)->post($endpoint, [
                'contents' => [
                    ['parts' => [['text' => $promptText]]]
                ],
                'generationConfig' => [
                    'responseMimeType' => 'application/json',
                    'temperature' => 0.2,
                ]
            ]);

            if ($res->successful()) {
                $body = $res->json();
                $text = $body['candidates'][0]['content']['parts'][0]['text'] ?? '{}';
                $parsed = json_decode($text, true) ?: [];
                return response()->json([
                    'success' => true,
                    'enrichedItems' => $parsed['enrichedItems'] ?? $parsed,
                    'source' => 'gemini-api',
                ]);
            }

            return response()->json([
                'success' => false,
                'error' => 'Gagal memanggil Gemini API: ' . $res->body(),
                'enrichedItems' => [],
            ]);
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'error' => $th->getMessage(), 'enrichedItems' => []]);
        }
    }
}
