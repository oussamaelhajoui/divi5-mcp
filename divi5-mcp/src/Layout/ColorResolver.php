<?php
namespace Divi5Mcp\Layout;

/** Resolves a colour reference ($variable color token, var(--gcid-...), gcid-...) to the colour it stands for. */
interface ColorResolver
{
    /** The colour value (hex or rgb()) of a reference, or null when it is not a known reference. */
    public function resolve(string $value): ?string;
}
