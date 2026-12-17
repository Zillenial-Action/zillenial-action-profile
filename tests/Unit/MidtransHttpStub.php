<?php

namespace Tests\Unit;

/**
 * Dipakai ApiRequestor Midtrans sebagai pengganti panggilan HTTP, lewat alias Midtrans\MT_Tests.
 */
class MidtransHttpStub
{
    public static bool $stubHttp = false;

    public static string|\Stringable $stubHttpResponse = '';

    /** @var array<string, mixed> */
    public static array $lastHttpRequest = [];
}
