#!/usr/bin/make
# makefile for cap-rel dolibarr modules
#
# Makefile.local, when a workstation has one, carries THAT workstation:
# variables, and personal targets whose names Makefile.dist does not use. It
# is read first, then the shared chain below is read too -- always -- so a
# local file can no longer hide the targets of Makefile.dist.
SHELL = bash

-include Makefile.local
include Makefile.dist

# `make` alone shows the list of targets.
.DEFAULT_GOAL := help
