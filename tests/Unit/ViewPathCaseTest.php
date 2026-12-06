<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Pengaman huruf besar/kecil nama view. Windows tidak membedakan "Layouts" dan "layouts", tetapi Linux
 * (server Railway) membedakannya, jadi view yang jalan di laptop bisa error "View [...] not found" setelah deploy.
 * Tes ini memeriksa nama view tiap @extends/@include/view('...') terhadap nama file yang sungguh ada di folder.
 */
class ViewPathCaseTest extends TestCase
{
    private string $root;

    /**
     * View yang DIKETAHUI belum ada (bukan masalah huruf besar/kecil). Hapus entri ini begitu view-nya dibuat.
     * - owner.reports.print: tombol Print/Save as PDF di halaman laporan owner mengarah ke view yang belum pernah dibuat.
     */
    private const KNOWN_MISSING = ['owner.reports.print'];

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    private function existsExactCase(string $viewName): bool
    {
        $dir = $this->root . '/resources/views';
        $parts = explode('.', $viewName);

        foreach ($parts as $i => $part) {
            $want = $i === count($parts) - 1 ? $part . '.blade.php' : $part;

            if (! is_dir($dir) || ! in_array($want, scandir($dir), true)) {
                return false;
            }

            $dir .= '/' . $want;
        }

        return true;
    }

    /** @return array<int, string> daftar "file => nama view" */
    private function references(): array
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/resources/views', \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            preg_match_all('/@(?:extends|include|includeIf|includeFirst)\(\s*\'([^\'"]+)\'/', file_get_contents($file->getPathname()), $m);
            foreach ($m[1] as $name) {
                $found[] = substr($file->getPathname(), strlen($this->root) + 1) . ' => ' . $name;
            }
        }

        foreach (['app', 'routes'] as $folder) {
            $php = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/' . $folder, \FilesystemIterator::SKIP_DOTS));

            foreach ($php as $file) {
                if (! str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }

                preg_match_all('/\bview\(\s*\'([^\'"$]+)\'/', file_get_contents($file->getPathname()), $m);
                foreach ($m[1] as $name) {
                    $found[] = substr($file->getPathname(), strlen($this->root) + 1) . ' => ' . $name;
                }
            }
        }

        return array_values(array_filter($found, fn ($ref) => ! str_contains($ref, '::')));
    }

    public function test_semua_nama_view_cocok_dengan_huruf_pada_nama_file(): void
    {
        $missing = [];

        foreach ($this->references() as $ref) {
            [, $name] = explode(' => ', $ref, 2);

            if (! in_array($name, self::KNOWN_MISSING, true) && ! $this->existsExactCase($name)) {
                $missing[] = $ref;
            }
        }

        $this->assertSame([], $missing, "View tidak ditemukan (periksa huruf besar/kecil):\n" . implode("\n", $missing));
    }
}
