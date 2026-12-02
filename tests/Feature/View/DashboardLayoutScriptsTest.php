<?php

namespace Tests\Feature\View;

use Tests\TestCase;

class DashboardLayoutScriptsTest extends TestCase
{
    public function test_the_page_ready_script_is_a_file_loaded_last_in_the_layout(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/master.blade.php'));

        // Loaded without defer or async at the end of the body, where the inline script ran.
        $this->assertMatchesRegularExpression('#<script src="\{\{ URL::asset\(\'/js/layout-ready\.js\?v=1\'\) \}\}"></script>\s*</body>#', $layout);
        $this->assertFileExists(public_path('js/layout-ready.js'));
        $this->assertStringContainsString("\$('.select-state').selectize(", file_get_contents(public_path('js/layout-ready.js')));
        $this->assertStringNotContainsString('.selectize(', $layout);
        $this->assertStringNotContainsString('@if(0)', $layout, 'Script that is never rendered does not belong in the layout.');
    }

    /**
     * The layout loads Bootstrap for every page. A page that loads it a second time answers each
     * click twice: the account menu opens and closes at once, so nobody can log out from there.
     */
    public function test_no_page_loads_bootstrap_a_second_time(): void
    {
        $again = [];
        foreach ($this->views() as $name => $source) {
            if ($name !== 'layouts/master.blade.php' && str_contains($source, "@extends('layouts.master')") && preg_match('#<script[^>]+bootstrap(\.bundle)?(\.min)?\.js#', $source)) {
                $again[] = $name;
            }
        }

        $this->assertSame([], $again);
        $this->assertSame(1, substr_count(file_get_contents(resource_path('views/layouts/master.blade.php')), '/js/bootstrap.bundle.min.js'));
    }

    /**
     * A form left open takes in every field after it and swallows the forms that follow, the
     * Scan label box at the foot of the layout among them.
     */
    public function test_every_view_closes_the_forms_it_opens(): void
    {
        $unbalanced = [];
        foreach ($this->views() as $name => $source) {
            // Markup inside scripts and comments is text, not forms.
            $markup = preg_replace(['#<script\b.*?</script>#is', '#\{\{--.*?--\}\}#s', '#<!--.*?-->#s'], '', $source);
            $opened = preg_match_all('#<form\b#i', $markup);
            $closed = preg_match_all('#</form\s*>#i', $markup);
            if ($opened !== $closed) {
                $unbalanced[$name] = "$opened opened, $closed closed";
            }
        }

        $this->assertSame([], $unbalanced);
    }

    /**
     * @return array<string, string> every Blade view by its path under resources/views
     */
    private function views(): array
    {
        $views = [];
        $root = resource_path('views');
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with($file->getFilename(), '.blade.php')) {
                $views[ltrim(str_replace($root, '', $file->getPathname()), '/')] = file_get_contents($file->getPathname());
            }
        }
        ksort($views);
        $this->assertGreaterThan(100, count($views));

        return $views;
    }
}
