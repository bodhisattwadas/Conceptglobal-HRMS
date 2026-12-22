<?php

namespace App\Http\Controllers\AttendanceApp;

use App\Http\Controllers\Controller;
use Illuminate\Http\Response;

class SpaController extends Controller
{
    public function __invoke(): Response
    {
        $indexPath = public_path('attendance-app/index.html');

        if (! is_file($indexPath)) {
            return response(
                '<!doctype html><html><body style="font-family:sans-serif;padding:2rem">'
                .'<h2>QR Attendance App Not Built Yet</h2>'
                .'<p>Run <code>npm run build:attendance</code> and upload <code>public/attendance-app/</code>.</p>'
                .'</body></html>',
                503,
                ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']
            );
        }

        $html = (string) file_get_contents($indexPath);

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
        ]);
    }
}
