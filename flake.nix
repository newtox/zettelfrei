{
  description = "Zettelfrei";

  inputs = {
    nixpkgs.url = "github:NixOS/nixpkgs/nixos-unstable";
    flake-utils.url = "github:numtide/flake-utils";
  };

  outputs = { self, nixpkgs, flake-utils }:
    flake-utils.lib.eachDefaultSystem (system:
      let
        pkgs = import nixpkgs { inherit system; };

        php = pkgs.php85.withExtensions ({ enabled, all }: pkgs.lib.unique (enabled ++ (with all; [
          pdo_sqlite
          sqlite3
          intl
        ])));
      in
      {
        devShells.default = pkgs.mkShell {
          buildInputs = [
            php
            php.packages.composer
            pkgs.nodejs_24
            pkgs.sqlite
          ];

          shellHook = ''
            echo "Zettelfrei: PHP $(php -r 'echo PHP_VERSION;'), Node $(node -v)"
          '';
        };
      });
}
