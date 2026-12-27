<?php

namespace App\Features\Priv8Look;

use App\Models\Member;
use App\Support\ScriptPolicy;

/** priv8: 最初に開いたときの見た目を <head> に書く（manager-look）。描く前に当てるので、もとの色が一瞬見えることは無い */
final class LookHead
{
    private const BAR = '#priv8-look-bar{position:fixed;left:50%;bottom:calc(4.5rem + env(safe-area-inset-bottom));transform:translateX(-50%);z-index:60;display:flex;align-items:center;gap:.5rem;max-width:calc(100vw - 1.5rem);padding:.5rem .5rem .5rem 1rem;border-radius:999px;background:var(--card);color:var(--foreground);border:1px solid var(--border);box-shadow:0 8px 24px rgb(0 0 0 / .3);font-size:.8125rem;white-space:nowrap}'
        .'#priv8-look-bar span{overflow:hidden;text-overflow:ellipsis}#priv8-look-bar button{border-radius:999px;padding:.375rem .75rem;cursor:pointer}'
        .'#priv8-look-bar button:nth-of-type(1){background:var(--primary);color:var(--primary-foreground)}@media(min-width:1024px){#priv8-look-bar{bottom:1.25rem}}';

    public static function render(): string
    {
        if (! Look::enabled()) {
            return '';
        }
        $member = auth()->user();
        $look = Look::for($member instanceof Member ? $member : null);
        // css は Color が確かめた色と、決まった模様だけでできている（LookStyle）
        $html = '<style>'.self::BAR.'</style><style id="priv8-look">'.$look['css'].'</style>';
        $run = ScriptPolicy::attribute(); // 無いと、画面の決まり（CSP）で動かない
        if (config('priv8.look_reach')) {
            $html .= "<script {$run}>document.documentElement.dataset.lookReach='1'</script>"; // Stock にも通す（resources/css/priv8-stock.css の終わり）
        }
        if ($look['scheme'] !== null) {
            $dark = $look['scheme'] === 'dark' ? 'true' : 'false';
            $html .= "<script {$run}>document.documentElement.dataset.look='{$look['scheme']}';document.documentElement.classList.toggle('dark',{$dark})</script>";
        }

        return $html;
    }
}
