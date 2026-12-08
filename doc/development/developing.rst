General
=======

.. toctree::
   :maxdepth: 2
   :glob:

   language-server/*

.. contents::
   :depth: 2
   :backlinks: none
   :local:

Package Structure
-----------------

Phpactor is divided into _packages_. Each package occupies a directory in
`lib/`. In addition there are extensions which integrate packages with
Phpactor which are in `lib/Extension`.

Tests and benchmarks are maintained in the package's directory, e.g.
`lib/WorseReflection/Tests`.


Building ``phactor.phar``
-------------------------

Phpactor uses `box <https://box-project.github.io/box/>`_ to create its
``.phar`` distribution file.

Install box and run ``box compile``, which will generate
``build/phpactor.phar``.
