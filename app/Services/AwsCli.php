<?php

namespace App\Services;

/**
 * The AWS CLI is fetched from Amazon as an archive and run as root by its installer. Amazon signs every archive;
 * nothing is installed that does not carry that signature.
 *
 * The key is the one of the "AWS CLI Team", as printed in the installation guide of the AWS CLI
 * (https://docs.aws.amazon.com/cli/latest/userguide/getting-started-install.html). Amazon lets it expire every
 * few years and prolongs it; a signature made by this very key still counts after that, which is why the check
 * asks for the fingerprint of the key that signed and not for what GnuPG thinks of the key's date.
 */
class AwsCli
{
    public const string FINGERPRINT = 'FB5DB77FD5C118B80511ADA8A6310ACC4672475C';

    public const string KEY = <<<'KEY'
    -----BEGIN PGP PUBLIC KEY BLOCK-----

    mQINBF2Cr7UBEADJZHcgusOJl7ENSyumXh85z0TRV0xJorM2B/JL0kHOyigQluUG
    ZMLhENaG0bYatdrKP+3H91lvK050pXwnO/R7fB/FSTouki4ciIx5OuLlnJZIxSzx
    PqGl0mkxImLNbGWoi6Lto0LYxqHN2iQtzlwTVmq9733zd3XfcXrZ3+LblHAgEt5G
    TfNxEKJ8soPLyWmwDH6HWCnjZ/aIQRBTIQ05uVeEoYxSh6wOai7ss/KveoSNBbYz
    gbdzoqI2Y8cgH2nbfgp3DSasaLZEdCSsIsK1u05CinE7k2qZ7KgKAUIcT/cR/grk
    C6VwsnDU0OUCideXcQ8WeHutqvgZH1JgKDbznoIzeQHJD238GEu+eKhRHcz8/jeG
    94zkcgJOz3KbZGYMiTh277Fvj9zzvZsbMBCedV1BTg3TqgvdX4bdkhf5cH+7NtWO
    lrFj6UwAsGukBTAOxC0l/dnSmZhJ7Z1KmEWilro/gOrjtOxqRQutlIqG22TaqoPG
    fYVN+en3Zwbt97kcgZDwqbuykNt64oZWc4XKCa3mprEGC3IbJTBFqglXmZ7l9ywG
    EEUJYOlb2XrSuPWml39beWdKM8kzr1OjnlOm6+lpTRCBfo0wa9F8YZRhHPAkwKkX
    XDeOGpWRj4ohOx0d2GWkyV5xyN14p2tQOCdOODmz80yUTgRpPVQUtOEhXQARAQAB
    tCFBV1MgQ0xJIFRlYW0gPGF3cy1jbGlAYW1hem9uLmNvbT6JAlQEEwEIAD4CGwMF
    CwkIBwIGFQoJCAsCBBYCAwECHgECF4AWIQT7Xbd/1cEYuAURraimMQrMRnJHXAUC
    akV0ygUJDqP4lQAKCRCmMQrMRnJHXFHjD/9eyZLYcKuQOlLvtqSDtUBiEZf6ZZjM
    i3ygYH8rJNtuToUH+HvSpe819urJCquXhDrlK6N+aqW0hCLtNABJG/vsafIgvIYJ
    hSGgpgtNnQyMV1jViRWqPjbouw8OkYKBThUfT1i2Y+wn58ifs6ODBCmTexWtXspA
    Si+Gt49xDOW0APmbOPnI+a4HJW6tVEo6MWS0WjzpiBayR3d1A4pt4YrPfSdDgpLo
    h2SLQqlRqvvVZJaWBjhkErNFpfsBA06sDcPEOb0G8LBUbR4WOcdvhe5LubJbZuxC
    AG9kNPCVeQP1ixwjgjXKysaxeQ6rv0VzIQgRp6tLVLWhy6AKDNvLjFSsmXZ1Wl08
    Y/RlOHXlzLuQMRE6sR1wOdRxc9TsrNWTGiBK65cvSWOy03JeBkQQ8pesqltiyxI9
    U21kkgiXtTSKNGfKK8pO27D81YANhRqPK7iTp6kuFiY2WtOg90KTMNlIT+Ff85Y2
    b1rHj6Z0SrCkJujhWk3IBPic/wJgz01LEc/OAdUPlby90RJZcIBhSlWhT7mXnXIO
    c0HWlNQrns2s3CTyYwZSiSlYe9ApeLwhjDo8NhbFuCAy61l6O5UsR4AfZxx/rGKv
    2wFb1/RN/P4gNe6vmxZAPjR0AQcwD3tc2McimOLr/22kmPz8IH3I0X7WoSFr0Biz
    E91G7bb0hOb/cA==
    =knv7
    -----END PGP PUBLIC KEY BLOCK-----
    KEY;

    /**
     * Shell commands, joined by &&, that fetch the archive into the current directory as aws.zip and only
     * succeed when it carries a signature of the AWS CLI team. Meant to run in a fresh, private directory.
     */
    public static function fetchVerified(): string
    {
        $key = implode(' ', array_map('escapeshellarg', explode("\n", self::KEY)));
        $url = 'https://awscli.amazonaws.com/awscli-exe-linux-$(uname -m).zip';
        $curl = 'curl -fsS --proto "=https" --tlsv1.2';

        return implode(' && ', [
            $curl.' "'.$url.'" -o aws.zip',
            $curl.' "'.$url.'.sig" -o aws.zip.sig',
            '{ command -v gpg > /dev/null 2>&1 || sudo apt-get install -y -q gnupg > /dev/null 2>&1; }',
            'mkdir -m 700 gnupg',
            "printf '%s\\n' ".$key.' > aws-cli-team.asc',
            'GNUPGHOME="$PWD/gnupg" gpg --batch --quiet --import aws-cli-team.asc 2> /dev/null',
            'GNUPGHOME="$PWD/gnupg" gpg --batch --status-fd 1 --verify aws.zip.sig aws.zip 2> /dev/null | grep -q "^\\[GNUPG:\\] VALIDSIG '.self::FINGERPRINT.' "',
        ]);
    }
}
