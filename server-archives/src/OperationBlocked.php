<?php

namespace ServerArchives;

/** Only extension-authored, non-sensitive messages may be shown in the operation history. */
final class OperationBlocked extends \RuntimeException {}
