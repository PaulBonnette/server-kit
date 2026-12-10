<?php

namespace PaulBonnette\ServerKit;

/**
 * The project server-kit deploys and compares servers with: its git repository,
 * front end and app folder name. Normally the Laravel project it runs in; the
 * selftest points it at the test app it cloned (config server-kit.project).
 */
final class Project
{
    public static function path(): string
    {
        return (string) (config('server-kit.project') ?: base_path());
    }
}
