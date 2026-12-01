<?php

// The presets of the installed Pest over App, with no class exempt: a finding changes the code.

arch('php')->preset()->php();

arch('laravel')->preset()->laravel();

arch('security')->preset()->security();
