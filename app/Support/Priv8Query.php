<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/** priv8: URL の値を文字で読む。同じ名前を重ねた配列（?q[]=x）で来たら、無かったことにする。 */
final class Priv8Query
{
    public static function text(Request $request, string $key, string $default = ''): string
    {
        $value = $request->query($key, $default);

        return is_string($value) ? $value : $default;
    }
}
